<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Notifications;

use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Domain\Identity\Base64Url;
use Quelora\Comments\Domain\Notifications\Push\PushDelivery;
use Quelora\Comments\Domain\Notifications\Push\PushNotificationJob;
use Quelora\Comments\Infrastructure\Cache\WordPressObjectCache;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Integrations\WebPush\P256;
use Quelora\Comments\Integrations\WebPush\PushEndpoint;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Integration\Api\Public\Comments\CommentsTestCase;
use Quelora\Comments\Tests\Unit\Integrations\WebPush\WebPushVectors;

/**
 * Web Push (decision D141): the subscribe and unsubscribe routes with the cloud's bodies and answers, and the
 * notifications the e-mails would carry, queued for the members who subscribed and sent from the job queue encrypted
 * for their browser (RFC 8291) with the site's VAPID signature (RFC 8292). Push services are answered through
 * `pre_http_request`, so nothing leaves the test.
 */
final class PushNotificationsTest extends CommentsTestCase
{
    private const ENDPOINT = 'https://push.example.com/send/one';

    /**
     * Requests the push services received.
     *
     * @var list<array{url: string, headers: array<string, string>, body: string}>
     */
    private array $pushes = [];

    /**
     * The status the push service answers, and its headers.
     *
     * @var array{int, array<string, string>}
     */
    private array $answer = [201, []];

    /** @var list<array<string, int>> */
    private array $batches = [];

    /** The browser's keys: [private, public, auth]. */
    private array $browser = [];

    public function set_up(): void
    {
        parent::set_up();
        $this->db()->query($this->db()->prepare('DELETE FROM %i', $this->table(TableRegistry::JOBS)));
        Plugin::pushKeys()->setEnabled(true);
        [$private, $public] = P256::generate();
        $this->browser = [$private, $public, random_bytes(16)];
        // The tests' push service, added to the browsers' own as a site would (PushEndpoint::FILTER).
        add_filter(PushEndpoint::FILTER, static fn (): array => ['push.example.com']);
        add_filter('pre_http_request', function (mixed $short, array $args, string $url): mixed {
            if (!str_starts_with($url, 'https://push.example.com/')) {
                return $short;
            }
            $this->pushes[] = ['url' => $url, 'headers' => $args['headers'], 'body' => (string) $args['body']];

            return [
                'headers' => $this->answer[1],
                'body' => '',
                'response' => ['code' => $this->answer[0], 'message' => ''],
                'cookies' => [],
                'filename' => null,
            ];
        }, 10, 3);
        add_action(PushDelivery::ACTION, function (array $counts): void {
            $this->batches[] = $counts;
        });
    }

    public function tear_down(): void
    {
        delete_option(OptionNames::PUSH);
        delete_option(OptionNames::PUSH_PRIVATE_KEY);
        parent::tear_down();
    }

    public function test_subscribing_answers_as_the_cloud_and_stores_one_row_per_endpoint(): void
    {
        $created = $this->subscribe($this->user1);
        $updated = $this->subscribe($this->user1);

        $this->assertSame(200, $created->get_status());
        $this->assertSame(
            ['success' => true, 'message' => 'Subscription created', 'subscriptionId' => 'sub-one'],
            $this->body($created)
        );
        $this->assertSame('Subscription updated', $this->body($updated)['message']);
        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame($this->user1['profile']->id, $rows[0]['profile_id']);
        $this->assertSame(self::ENDPOINT, $rows[0]['endpoint']);
        $this->assertSame(Base64Url::encode($this->browser[1]), $rows[0]['p256dh']);
        $this->assertSame(Base64Url::encode($this->browser[2]), $rows[0]['auth']);
        $this->assertSame('web', $rows[0]['platform']);

        // The same browser subscribed by another member moves to that member.
        $this->subscribe($this->user2);
        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame($this->user2['profile']->id, $rows[0]['profile_id']);
    }

    public function test_incomplete_or_unsafe_subscriptions_are_refused(): void
    {
        $missing = $this->subscribe($this->user1, ['endpoint' => null]);
        $this->assertSame([400, ['error' => 'Incomplete subscription data']], [
            $missing->get_status(),
            $this->body($missing),
        ]);
        foreach (
            [
                ['endpoint' => 'http://push.example.com/send/one'],
                ['endpoint' => 'https://localhost/push'],
                ['endpoint' => 'https://10.0.0.1/push'],
                ['endpoint' => 'https://metadata.internal/latest'],
                ['endpoint' => 'https://push.example.net/send/one'],
                ['endpoint' => 'https://169.254.169.254.nip.io/latest/meta-data'],
                ['keys' => ['p256dh' => base64_encode(random_bytes(65)), 'auth' => base64_encode(random_bytes(16))]],
                ['keys' => ['p256dh' => base64_encode($this->browser[1]), 'auth' => base64_encode(random_bytes(8))]],
                ['platform' => 'fax'],
                ['subscriptionId' => 'with spaces'],
            ] as $index => $change
        ) {
            // Two members share the cases: the strict limiter lets one member send 10 requests in 2 s.
            $response = $this->subscribe($index < 6 ? $this->user1 : $this->user2, $change);
            $this->assertSame(
                [400, ['error' => 'Invalid subscription data']],
                [$response->get_status(), $this->body($response)],
                (string) wp_json_encode($change)
            );
        }
        $anonymous = $this->dispatch('POST', '/notifications/subscribe', [], $this->subscription());
        $this->assertSame(401, $anonymous->get_status());
        $this->assertSame([], $this->rows());
    }

    public function test_nothing_is_stored_while_push_is_off(): void
    {
        Plugin::pushKeys()->setEnabled(false);

        $response = $this->subscribe($this->user1);

        $this->assertSame([403, ['error' => 'Push notifications are off']], [
            $response->get_status(),
            $this->body($response),
        ]);
        $this->assertSame([], $this->rows());
    }

    public function test_unsubscribing_removes_only_ones_own_subscription(): void
    {
        $this->subscribe($this->user1);
        $headers = fn (array $user): array => ['Authorization' => 'Bearer ' . $user['token']];

        $none = $this->dispatch('POST', '/notifications/unsubscribe', $headers($this->user1), []);
        $other = $this->dispatch('POST', '/notifications/unsubscribe', $headers($this->user2), [
            'subscriptionId' => 'sub-one',
        ]);
        $done = $this->dispatch('POST', '/notifications/unsubscribe', $headers($this->user1), [
            'subscriptionId' => 'sub-one',
        ]);
        $again = $this->dispatch('POST', '/notifications/unsubscribe', $headers($this->user1), [
            'subscriptionId' => 'sub-one',
        ]);

        $this->assertSame([400, ['error' => 'subscriptionId required']], [$none->get_status(), $this->body($none)]);
        $this->assertSame([404, ['error' => 'Subscription not found']], [$other->get_status(), $this->body($other)]);
        $this->assertSame(
            [200, ['success' => true, 'message' => 'Unsubscribed successfully']],
            [$done->get_status(), $this->body($done)]
        );
        $this->assertSame(404, $again->get_status());
        $this->assertSame([], $this->rows());
    }

    public function test_a_reply_is_pushed_encrypted_and_signed_to_the_parents_author(): void
    {
        $this->subscribe($this->user1);

        $id = $this->reply($this->user2, 'A pushed answer');

        $this->assertSame([], $this->pushes, 'Nothing is sent during the request.');
        $this->assertSame(2, $this->runJobs(), 'The e-mail and the push.');
        $this->assertCount(1, $this->pushes);
        $push = $this->pushes[0];
        $this->assertSame(self::ENDPOINT, $push['url']);
        $this->assertSame('aes128gcm', $push['headers']['Content-Encoding']);
        $this->assertSame('86400', $push['headers']['TTL']);
        $this->assertSame('normal', $push['headers']['Urgency']);
        $public = (string) Plugin::pushKeys()->publicKey();
        $this->assertMatchesRegularExpression(
            '/^vapid t=[\w-]+\.[\w-]+\.[\w-]+, k=' . $public . '$/D',
            $push['headers']['Authorization']
        );
        // RFC 8292 `sub`: the site's address, never the administrator's e-mail (the token goes to the service).
        update_option('admin_email', 'owner@blog.example.org');
        preg_match('/t=[\w-]+\.([\w-]+)\./', $push['headers']['Authorization'], $claims);
        $claims = json_decode((string) Base64Url::decode($claims[1]), true);
        $this->assertSame(home_url('/'), $claims['sub']);
        $this->assertSame('https://push.example.com', $claims['aud']);
        $this->assertSame(home_url('/'), Plugin::pushSubject());
        $this->assertStringNotContainsString('owner@', (string) wp_json_encode($claims));
        add_filter('quelora_comments_push_subject', static fn (): string => 'javascript:alert(1)');
        $this->assertSame(home_url('/'), Plugin::pushSubject(), 'Only an https: or mailto: URL replaces it.');
        add_filter('quelora_comments_push_subject', static fn (): string => 'mailto:push@blog.example.org', 11);
        $this->assertSame('mailto:push@blog.example.org', Plugin::pushSubject());
        $plain = WebPushVectors::decrypt($push['body'], $this->browser[0], $this->browser[1], $this->browser[2]);
        $this->assertNotNull($plain, 'The browser opens the message.');
        $message = json_decode($plain, true);
        $this->assertSame('New comment', $message['title']);
        $this->assertSame('fixturetwo commented on your post: Contract fixture comment (edited)', $message['body']);
        $this->assertSame('reply', $message['type']);
        $this->assertSame(
            get_permalink((int) $this->post->wpPostId) . '#QUELORA-Q-' . $this->post->entity . '-'
                . $this->vars['COMMENT_ID'] . '-' . $id,
            $message['url']
        );
        $this->assertSame($this->post->entity, $message['entity']);
        $this->assertSame($this->vars['COMMENT_ID'], $message['commentId']);
        $this->assertSame($id, $message['replyId']);
        $this->assertSame([['sent' => 1, 'failed' => 0, 'removed' => 0]], $this->batches);
    }

    public function test_a_subscription_the_service_reports_gone_is_removed(): void
    {
        $this->subscribe($this->user1);
        $this->answer = [410, []];

        $this->reply($this->user2, 'To a browser that unsubscribed');
        $this->runJobs();

        $this->assertCount(1, $this->pushes);
        $this->assertSame([], $this->rows());
        $this->assertSame([['sent' => 0, 'failed' => 0, 'removed' => 1]], $this->batches);
    }

    public function test_a_busy_service_is_tried_again_after_its_delay(): void
    {
        $this->subscribe($this->user1);
        $this->answer = [503, ['retry-after' => '120']];

        $this->reply($this->user2, 'Sent later');
        $this->runJobs();

        $this->assertCount(1, $this->pushes);
        $this->assertCount(1, $this->rows(), 'Kept.');
        $this->assertSame([JobStatus::PENDING, JobStatus::SUCCESS], $this->pushJobs(), 'A retry waits.');
        $this->assertSame(0, $this->runJobs(), 'Not before the delay.');

        $this->answer = [201, []];
        $this->clock->advance(121_000);
        $this->assertSame(1, $this->runJobs());
        $this->assertCount(2, $this->pushes);
        $this->assertSame(
            [['sent' => 0, 'failed' => 1, 'removed' => 0], ['sent' => 1, 'failed' => 0, 'removed' => 0]],
            $this->batches
        );
    }

    public function test_members_who_turned_push_off_and_sites_with_push_off_queue_nothing(): void
    {
        $this->subscribe($this->user1);
        $this->db()->update(
            $this->table(TableRegistry::PROFILES),
            ['settings_notifications_push' => 0],
            ['_id' => $this->user1['profile']->id]
        );
        $this->reply($this->user2, 'Push turned off by the member');
        $this->assertSame([], $this->pushJobs());

        $this->db()->update(
            $this->table(TableRegistry::PROFILES),
            ['settings_notifications_push' => 1, 'settings_notifications_comments' => 0],
            ['_id' => $this->user1['profile']->id]
        );
        $this->clock->advance(60_000);
        $this->reply($this->user2, 'Reply notifications turned off');
        $this->assertSame([], $this->pushJobs());

        $this->db()->update(
            $this->table(TableRegistry::PROFILES),
            ['settings_notifications_comments' => 1],
            ['_id' => $this->user1['profile']->id]
        );
        Plugin::pushKeys()->setEnabled(false);
        $this->clock->advance(60_000);
        $this->reply($this->user2, 'Push turned off by the site');
        $this->assertSame([], $this->pushJobs());
    }

    public function test_in_cloud_mode_the_queued_pushes_wait(): void
    {
        $this->subscribe($this->user1);
        $this->reply($this->user2, 'Queued in local mode');
        update_option(OptionNames::MODE, CloudMode::CLOUD);

        do_action(JobScheduler::RUN_HOOK);

        $this->assertSame([JobStatus::PENDING], $this->pushJobs());
        $this->assertSame([], $this->pushes);
        update_option(OptionNames::MODE, CloudMode::LOCAL);
    }

    public function test_the_config_carries_the_public_key_while_push_is_on(): void
    {
        $on = $this->body($this->dispatch('GET', '/config'));
        Plugin::pushKeys()->setEnabled(false);
        $off = $this->body($this->dispatch('GET', '/config'));

        $this->assertSame(Plugin::pushKeys()->state()['publicKey'], $on['vapid']['publicKey']);
        $this->assertNotNull($on['vapid']['publicKey']);
        $this->assertNull($off['vapid']['publicKey']);
        $this->assertNotSame($on['configVersion'], $off['configVersion']);
    }

    public function test_the_subscriptions_are_exported_without_keys_and_erased(): void
    {
        $this->subscribe($this->user1);
        $email = (string) get_userdata($this->user1['userId'])->user_email;
        // Built as the privacy tests do: a transaction that never commits the test's own.
        $tools = Plugin::privacyTools(
            $this->db(),
            new TableRegistry($this->db()->prefix),
            $this->clock,
            new Transaction($this->db(), true),
            new WordPressObjectCache()
        );
        $exporters = $tools->addExporters([]);
        $erasers = $tools->addErasers([]);

        $export = $exporters['quelora-comments-push-subscriptions']['callback']($email, 1);

        $this->assertTrue($export['done']);
        $this->assertCount(1, $export['data']);
        $values = array_column($export['data'][0]['data'], 'value', 'name');
        $this->assertSame(self::ENDPOINT, $values['Push service address']);
        $this->assertSame('web', $values['Platform']);
        $flat = (string) wp_json_encode($export);
        $this->assertStringNotContainsString(Base64Url::encode($this->browser[2]), $flat, 'No auth secret.');
        $this->assertStringNotContainsString(Base64Url::encode($this->browser[1]), $flat, 'No key.');

        foreach ($erasers as $key => $eraser) {
            if (str_starts_with((string) $key, 'quelora-comments')) {
                for ($page = 1; $page < 20; ++$page) {
                    if (true === $eraser['callback']($email, $page)['done']) {
                        break;
                    }
                }
            }
        }
        $this->assertSame([], $this->rows());
    }

    /**
     * Subscribes a scenario user's browser, with the body the widget sends (keys in standard base64, `btoa`).
     *
     * @param array{token: string}   $user
     * @param array<string, mixed>   $change Fields to replace (null drops one).
     */
    private function subscribe(array $user, array $change = []): \WP_REST_Response
    {
        return $this->dispatch(
            'POST',
            '/notifications/subscribe',
            ['Authorization' => 'Bearer ' . $user['token']],
            array_filter(array_merge($this->subscription(), $change), static fn (mixed $value): bool => null !== $value)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function subscription(): array
    {
        return [
            'subscriptionId' => 'sub-one',
            'platform' => 'web',
            'endpoint' => self::ENDPOINT,
            'keys' => ['p256dh' => base64_encode($this->browser[1]), 'auth' => base64_encode($this->browser[2])],
        ];
    }

    /**
     * Replies to COMMENT_ID (fixtureone's); returns the reply's id.
     *
     * @param array{token: string} $user
     */
    private function reply(array $user, string $text): string
    {
        $response = $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars['COMMENT_ID'] . '/reply',
            ['Authorization' => 'Bearer ' . $user['token']],
            ['text' => $text]
        );
        $this->assertSame(201, $response->get_status());

        return (string) $this->body($response)['comment']['_id'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return $this->db()->get_results(
            $this->db()->prepare('SELECT * FROM %i', $this->table(TableRegistry::PUSH_SUBSCRIPTIONS)),
            ARRAY_A
        );
    }

    /**
     * The statuses of the push jobs, sorted (job ids are not in creation order).
     *
     * @return list<string>
     */
    private function pushJobs(): array
    {
        $statuses = array_values(array_map('strval', $this->db()->get_col($this->db()->prepare(
            'SELECT status FROM %i WHERE type = %s',
            $this->table(TableRegistry::JOBS),
            PushNotificationJob::TYPE
        ))));
        sort($statuses);

        return $statuses;
    }
}
