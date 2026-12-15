<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Push;

use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Domain\Identity\Base64Url;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Push\PushSubscriptionRepository;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\SystemClock;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Integrations\WebPush\P256;
use Quelora\Comments\Integrations\WebPush\PushEndpoint;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;
use Quelora\Comments\Tests\Unit\Integrations\WebPush\WebPushVectors;

/**
 * The Push section of the Settings tab (decision D141): `/settings/push`, its rotation and its test notification;
 * administrators only, and only in local mode for the writes.
 */
final class PushSettingsTest extends AdminRoutesTestCase
{
    /** @var list<array{url: string, body: string}> */
    private array $pushes = [];

    public function set_up(): void
    {
        parent::set_up();
        add_filter(PushEndpoint::FILTER, static fn (): array => ['push.example.com']);
        add_filter('pre_http_request', function (mixed $short, array $args, string $url): mixed {
            if (!str_starts_with($url, 'https://push.example.com/')) {
                return $short;
            }
            $this->pushes[] = ['url' => $url, 'body' => (string) $args['body']];

            return ['headers' => [], 'body' => '', 'response' => ['code' => 201, 'message' => ''], 'cookies' => []];
        }, 10, 3);
    }

    public function tear_down(): void
    {
        delete_option(OptionNames::PUSH);
        delete_option(OptionNames::PUSH_PRIVATE_KEY);
        update_option(OptionNames::MODE, CloudMode::LOCAL);
        parent::tear_down();
    }

    public function test_turning_push_on_makes_keys_and_off_keeps_them(): void
    {
        $this->logIn('administrator');

        $before = $this->body($this->call('GET', '/settings/push'));
        $on = $this->body($this->call('PUT', '/settings/push', ['enabled' => true]));
        $off = $this->body($this->call('PUT', '/settings/push', ['enabled' => false]));

        $this->assertSame([
            'success' => true,
            'enabled' => false,
            'publicKey' => null,
            'createdAt' => null,
            'keyUnreadable' => false,
            'subscriptions' => 0,
            'mySubscriptions' => 0,
            'cloud' => false,
        ], $before);
        $this->assertTrue($on['enabled']);
        $this->assertTrue(P256::isPublicKey((string) Base64Url::decode((string) $on['publicKey'])));
        $this->assertIsInt($on['createdAt']);
        $this->assertFalse($off['enabled']);
        $this->assertSame($on['publicKey'], $off['publicKey']);
        $this->assertStringNotContainsString('private', (string) wp_json_encode($on));
        $this->assertSame(400, $this->call('PUT', '/settings/push', ['enabled' => 'yes'])->get_status());
    }

    public function test_rotating_replaces_the_keys_and_removes_every_subscription(): void
    {
        $admin = $this->logIn('administrator');
        $this->call('PUT', '/settings/push', ['enabled' => true]);
        $before = $this->body($this->call('GET', '/settings/push'))['publicKey'];
        $this->subscribeMember($admin);
        $this->assertSame(1, $this->body($this->call('GET', '/settings/push'))['mySubscriptions']);

        $after = $this->body($this->call('POST', '/settings/push/rotate'));

        $this->assertNotSame($before, $after['publicKey']);
        $this->assertTrue($after['enabled']);
        $this->assertSame(0, $after['subscriptions']);
    }

    public function test_the_test_reaches_the_administrators_own_browsers(): void
    {
        $admin = $this->logIn('administrator');
        $off = $this->call('POST', '/settings/push/test');
        $this->call('PUT', '/settings/push', ['enabled' => true]);
        $unsubscribed = $this->call('POST', '/settings/push/test');
        [$private, $public, $auth] = $this->subscribeMember($admin);

        $sent = $this->call('POST', '/settings/push/test');

        $this->assertSame([409, 'push_off'], [$off->get_status(), $this->body($off)['code']]);
        $this->assertSame(
            [409, 'not_subscribed'],
            [$unsubscribed->get_status(), $this->body($unsubscribed)['code']]
        );
        $this->assertSame(['success' => true, 'sent' => 1, 'failed' => 0, 'removed' => 0], $this->body($sent));
        $this->assertCount(1, $this->pushes);
        $plain = WebPushVectors::decrypt($this->pushes[0]['body'], $private, $public, $auth);
        $message = json_decode((string) $plain, true);
        $this->assertSame('test', $message['type']);
        $this->assertSame(home_url('/'), $message['url']);
    }

    public function test_only_administrators_reach_the_section(): void
    {
        $this->logIn('editor');

        foreach ([['GET', '/settings/push'], ['PUT', '/settings/push'], ['POST', '/settings/push/rotate']] as $route) {
            $this->assertSame(403, $this->call($route[0], $route[1], ['enabled' => true])->get_status());
        }
        $this->assertFalse(get_option(OptionNames::PUSH));
    }

    public function test_in_cloud_mode_the_section_only_reads(): void
    {
        $this->logIn('administrator');
        update_option(OptionNames::MODE, CloudMode::CLOUD);

        $state = $this->call('GET', '/settings/push');
        $write = $this->call('PUT', '/settings/push', ['enabled' => true]);

        $this->assertSame(200, $state->get_status());
        $this->assertTrue($this->body($state)['cloud']);
        $this->assertSame([409, 'cloud_mode'], [$write->get_status(), $this->body($write)['code']]);
        $this->assertSame(409, $this->call('POST', '/settings/push/rotate')->get_status());
        $this->assertFalse(get_option(OptionNames::PUSH));
    }

    /**
     * Gives the WordPress user a profile and a subscribed browser; returns the browser's keys.
     *
     * @return array{string, string, string}
     */
    private function subscribeMember(int $userId): array
    {
        global $wpdb;
        $tables = new TableRegistry($wpdb->prefix);
        $clock = new SystemClock();
        $now = SqlDateTime::fromMilliseconds($clock->milliseconds());
        $profileId = substr(hash('sha256', 'push-' . $userId), 0, 24);
        (new ProfileRepository($wpdb, $tables, $clock))->insert(new ProfileRecord(
            $profileId,
            hash('sha256', (string) $userId),
            'admin' . $userId,
            $now,
            $now,
            $now,
            $now,
            $now,
            wpUserId: $userId
        ));
        [$private, $public] = P256::generate();
        $auth = random_bytes(16);
        (new PushSubscriptionRepository($wpdb, $tables, $clock, ObjectIdGenerator::fromSystem()))->save(
            $profileId,
            'sub-admin',
            'https://push.example.com/admin',
            Base64Url::encode($public),
            Base64Url::encode($auth),
            'web'
        );

        return [$private, $public, $auth];
    }
}
