<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud;

use Quelora\Comments\Cloud\Sync\CloudBackfillJob;
use Quelora\Comments\Cloud\Sync\CloudPostStatusJob;
use Quelora\Comments\Cloud\Sync\CloudPostUpsertJob;
use Quelora\Comments\Cloud\Sync\CloudProfileEraseJob;
use Quelora\Comments\Cloud\Sync\CloudProfileSync;
use Quelora\Comments\Cloud\Sync\CloudProfileUpsertJob;
use Quelora\Comments\Cloud\Sync\CloudSyncJobs;
use Quelora\Comments\Domain\Notifications\Email\NotificationEmailJob;
use Quelora\Comments\Domain\Posts\PostBackfillJob;
use Quelora\Comments\Domain\Profiles\ProfileRelationsEraseJob;
use Quelora\Comments\Infrastructure\Id\AuthorId;
use Quelora\Comments\Infrastructure\Jobs\ActivityPurgeJob;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Integrations\NativeComments\NativeImportJob;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;

/**
 * WordPress → cloud sync (stage 5.4, specs/cloud-mode.md §6.1, §6.4, §8): in cloud mode WordPress events queue the
 * cloud sync jobs, and one run of the queue sends them to the mock cloud; failures back off and show in the Cloud
 * tab's status and the jobs screen; a refused key pauses the cloud jobs until the site connects again; the local
 * community tables stay as they were, except the entity map (decision D96).
 */
final class CloudSyncTest extends CloudSyncTestCase
{
    public function test_in_cloud_mode_the_cloud_hooks_take_the_place_of_the_local_ones(): void
    {
        $owners = static function (string $hook): array {
            global $wp_filter;
            $owners = [];
            foreach ($wp_filter[$hook]->callbacks ?? [] as $priority => $registered) {
                foreach ($registered as $callback) {
                    $function = $callback['function'];
                    if (is_array($function) && is_object($function[0])) {
                        $class = get_class($function[0]);
                        $short = substr((string) strrchr($class, '\\'), 1);
                        if (str_starts_with($class, 'Quelora\\Comments\\') && !str_contains($class, '\\Tests\\')) {
                            $owners[] = $short . '::' . $function[1] . '@' . $priority;
                        }
                    }
                }
            }
            sort($owners);

            return $owners;
        };

        $this->assertSame(['CloudSyncHooks::onSaved@20', 'PostHooks::onSaved@10'], $owners('wp_after_insert_post'));
        $this->assertSame(['CloudSyncHooks::onTrashed@10'], $owners('trashed_post'));
        // Restoring leaves a draft: it goes back to the cloud when it is published again (wp_after_insert_post).
        $this->assertSame([], $owners('untrashed_post'));
        $this->assertSame([], $owners('deleted_post'));
        $this->assertSame(['CloudSyncHooks::onDeleting@10'], $owners('before_delete_post'));
        $this->assertSame(['CloudSyncHooks::onUserChanged@10'], $owners('user_register'));
        $this->assertSame(['CloudSyncHooks::onUserChanged@10'], $owners('profile_update'));
        $this->assertSame(['CloudSyncHooks::onDeletedUser@10'], $owners('deleted_user'));
        $this->assertSame(
            ['CloudSyncHooks::onPostTypesUpdated@20', 'PostBackfill::onPostTypesUpdated@10'],
            $owners('update_option_' . OptionNames::POST_TYPES)
        );
        $this->assertContains('CloudSyncHooks::flush@10', $owners('shutdown'));
    }

    public function test_publishing_a_post_reaches_the_cloud_within_one_queue_run(): void
    {
        $before = self::communityRows();
        $postId = self::factory()->post->create([
            'post_status' => 'publish',
            'post_title' => 'Cloud bound',
            'tags_input' => ['sync'],
        ]);
        wp_update_post(['ID' => $postId, 'post_title' => 'Cloud bound, edited']);
        self::endRequest();

        $this->assertSame([], $this->cloud->requests, 'The hooks only queue.');
        $this->assertSame([['posts' => [$postId]]], array_column(self::jobsOf(CloudPostUpsertJob::TYPE), 'payload'));

        self::runQueue();

        $node = $this->cloud->nodes[self::entity($postId)] ?? [];
        $this->assertSame('post-' . $postId, $node['nodeId'] ?? null);
        $this->assertSame('Cloud bound, edited', $node['title'] ?? null, 'Coalesced: sent as it is when the job runs.');
        $this->assertSame(get_permalink($postId), $node['link'] ?? null);
        $this->assertSame(['sync'], $node['tags'] ?? null);
        $this->assertSame(['POST /client/' . $this->siteCid . '/v1/nodes/batch-upsert'], $this->cloudCalls());
        $this->assertSame([], self::jobsOf(CloudPostUpsertJob::TYPE));

        // The entity map is the one local write (D96).
        $after = self::communityRows();
        $posts = $this->tablePrefix() . 'quelora_posts';
        $this->assertSame($before[$posts] + 1, $after[$posts]);
        unset($before[$posts], $after[$posts], $before[$this->tablePrefix() . 'quelora_jobs']);
        unset($after[$this->tablePrefix() . 'quelora_jobs']);
        $this->assertSame($before, $after, 'No other community table changed.');
    }

    public function test_a_draft_and_a_post_of_a_disabled_type_are_not_sent(): void
    {
        self::factory()->post->create(['post_status' => 'draft']);
        register_post_type('quelora_hidden', ['public' => false]);
        self::factory()->post->create(['post_status' => 'publish', 'post_type' => 'quelora_hidden']);
        self::endRequest();

        $this->assertSame([], self::jobsOf(CloudPostUpsertJob::TYPE));
    }

    public function test_trashing_and_restoring_a_post_reaches_the_cloud(): void
    {
        $postId = self::factory()->post->create(['post_status' => 'publish']);
        self::endRequest();
        self::runQueue();
        $entity = self::entity($postId);
        $local = $this->localPost($entity);

        wp_trash_post($postId);
        self::endRequest();
        $this->assertSame(
            [CloudPostStatusJob::payload($entity, true)],
            array_column(self::jobsOf(CloudPostStatusJob::TYPE), 'payload')
        );
        self::runQueue();
        $this->assertSame('trash', $this->cloud->nodes[$entity]['status']);

        // WordPress restores a draft (since 5.6): the cloud keeps it in its trash until it is published (D111).
        wp_untrash_post($postId);
        self::endRequest();
        self::runQueue();
        $this->assertSame('draft', get_post_status($postId));
        $this->assertSame('trash', $this->cloud->nodes[$entity]['status']);

        wp_publish_post($postId);
        self::endRequest();
        self::runQueue();
        $this->assertSame('active', $this->cloud->nodes[$entity]['status']);

        $patches = array_filter($this->cloudCalls(), static fn (string $call): bool => str_starts_with($call, 'PATCH'));
        $this->assertSame(['PATCH /client/trash', 'PATCH /client/restore'], array_values($patches));
        // The entity map's own save of the published post touches its updated_at only.
        $frozen = static fn (?array $row): array => array_diff_key($row ?? [], ['updated_at' => true]);
        $this->assertSame($frozen($local), $frozen($this->localPost($entity)), 'The local post is frozen (D96).');
    }

    public function test_registering_and_updating_a_user_reaches_the_cloud(): void
    {
        $userId = self::factory()->user->create([
            'role' => 'subscriber',
            'user_email' => 'gale@example.test',
            'first_name' => 'Gale',
        ]);
        self::endRequest();
        $this->assertSame(
            [['users' => [$userId]]],
            array_column(self::jobsOf(CloudProfileUpsertJob::TYPE), 'payload')
        );
        self::runQueue();
        $author = AuthorId::fromUserId($userId);
        $this->assertSame('gale@example.test', $this->cloud->profiles[$author]['email'] ?? null);
        $this->assertSame('Gale', $this->cloud->profiles[$author]['given_name'] ?? null);
        $this->assertArrayHasKey('syncedAt', CloudProfileSync::state($userId)[$this->siteCid] ?? []);

        wp_update_user(['ID' => $userId, 'first_name' => 'Galen', 'user_email' => 'galen@example.test']);
        self::endRequest();
        self::runQueue();

        $this->assertSame(
            [
                'author' => $author,
                'given_name' => 'Galen',
                'family_name' => '',
                'email' => 'galen@example.test',
                'locale' => get_user_locale($userId),
            ],
            array_diff_key($this->lastBody()['items'][0] ?? [], ['picture' => true]),
            'The update reaches the cloud.'
        );
        $this->assertSame('Gale', $this->cloud->profiles[$author]['given_name'], 'Today the cloud keeps it (C6).');
    }

    public function test_an_update_changes_the_cloud_profile_once_the_cloud_takes_updates(): void
    {
        $this->cloud->withProfileUpdates();
        $userId = self::factory()->user->create(['role' => 'subscriber', 'first_name' => 'Hal']);
        self::endRequest();
        self::runQueue();

        wp_update_user(['ID' => $userId, 'first_name' => 'Hale']);
        self::endRequest();
        self::runQueue();

        $this->assertSame('Hale', $this->cloud->profiles[AuthorId::fromUserId($userId)]['given_name']);
    }

    public function test_values_cleared_in_wordpress_are_sent_cleared_and_leave_the_cloud(): void
    {
        $this->cloud->withProfileUpdates();
        update_option('show_avatars', '1');
        $userId = self::factory()->user->create([
            'role' => 'subscriber',
            'user_email' => 'ivy@example.test',
            'first_name' => 'Ivy',
            'last_name' => 'Stone',
        ]);
        self::endRequest();
        self::runQueue();
        $author = AuthorId::fromUserId($userId);
        $this->assertSame('Stone', $this->cloud->profiles[$author]['family_name'] ?? null);
        $this->assertIsString($this->cloud->profiles[$author]['picture'] ?? null);

        update_option('show_avatars', '0');
        wp_update_user(['ID' => $userId, 'first_name' => '', 'last_name' => '', 'user_email' => '']);
        self::endRequest();
        self::runQueue();

        $item = $this->lastBody()['items'][0] ?? [];
        $this->assertSame(
            [
                'author' => $author,
                'given_name' => '',
                'family_name' => '',
                'email' => '',
                'picture' => null,
                'locale' => get_user_locale($userId),
            ],
            $item,
            'Every field the plugin owns is sent, a cleared one empty (the cloud keeps a null name) or null (picture).'
        );
        $this->assertSame(
            ['author' => $author, 'picture' => null, 'locale' => get_user_locale($userId)],
            $this->cloud->profiles[$author],
            'The cloud no longer holds the names, the e-mail address or the picture.'
        );
    }

    public function test_a_name_longer_than_the_cloud_takes_is_sent_cut_to_100_characters(): void
    {
        $given = str_repeat('Ñandú', 30);
        $family = str_repeat("\u{1F600}", 60);
        self::factory()->user->create(['role' => 'subscriber', 'first_name' => $given, 'last_name' => $family]);
        self::endRequest();
        self::runQueue();

        $item = $this->lastBody()['items'][0] ?? [];
        $this->assertSame(150, mb_strlen($given, 'UTF-8'));
        $this->assertSame(mb_substr($given, 0, 100, 'UTF-8'), $item['given_name'] ?? null, 'Its first 100 characters.');
        $this->assertSame(
            str_repeat("\u{1F600}", 50),
            $item['family_name'] ?? null,
            'An emoji counts twice in the cloud (UTF-16 code units), and is never split.'
        );
    }

    public function test_the_members_own_locale_is_sent_else_the_sites(): void
    {
        $this->cloud->withProfileUpdates();
        $userId = self::factory()->user->create(['role' => 'subscriber', 'first_name' => 'Jo']);
        self::endRequest();
        self::runQueue();
        $author = AuthorId::fromUserId($userId);
        $this->assertSame(get_locale(), $this->lastBody()['items'][0]['locale'] ?? null, 'No language: the site\'s.');

        wp_update_user(['ID' => $userId, 'locale' => 'es_ES']);
        self::endRequest();
        self::runQueue();

        $this->assertSame('es_ES', $this->lastBody()['items'][0]['locale'] ?? null, 'The account\'s "Language".');
        $this->assertSame('es_ES', $this->cloud->profiles[$author]['locale'] ?? null);
    }

    public function test_deleting_a_user_erases_the_cloud_profile_instead_of_the_local_one(): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        $this->cloud->withProfileErase();
        $userId = self::factory()->user->create(['role' => 'subscriber']);
        self::endRequest();
        $author = AuthorId::fromUserId($userId);
        $before = self::communityRows();
        if (is_multisite()) {
            // Removing a member from one site keeps the account, and its cloud profile.
            wp_delete_user($userId);
            self::endRequest();
            $this->assertSame([], self::jobsOf(CloudProfileEraseJob::TYPE));
        }

        self::deleteAccount($userId);
        self::endRequest();

        $this->assertSame(
            [CloudProfileEraseJob::payload($author)],
            array_column(self::jobsOf(CloudProfileEraseJob::TYPE), 'payload')
        );
        $this->assertSame([], self::jobsOf(ProfileRelationsEraseJob::TYPE));
        self::runQueue();
        $this->assertSame('anonymize', $this->cloud->erased[$author] ?? null);
        $this->assertArrayNotHasKey($author, $this->cloud->profiles, 'The deleted user is not sent.');
        $after = self::communityRows();
        unset($before[$this->tablePrefix() . 'quelora_jobs'], $after[$this->tablePrefix() . 'quelora_jobs']);
        $this->assertSame($before, $after, 'No local erasure in cloud mode.');
    }

    public function test_until_the_cloud_offers_the_erasure_the_job_waits_and_shows(): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        $userId = self::factory()->user->create(['role' => 'subscriber']);
        self::endRequest();
        self::runQueue();

        self::deleteAccount($userId);
        self::endRequest();
        self::runQueue();

        $waiting = self::jobsOf(CloudProfileEraseJob::TYPE);
        $this->assertCount(1, $waiting);
        $this->assertSame(1, $waiting[0]['attempts']);
        $this->assertStringContainsString('quelora_cloud_refused: http_404', (string) $waiting[0]['last_error']);
        $this->logIn('administrator');
        $sync = $this->body($this->call('GET', '/cloud/status'))['sync'];
        $this->assertSame(
            ['pending' => 0, 'retrying' => 1, 'running' => 0, 'failed' => 0],
            $sync['jobs'][CloudProfileEraseJob::TYPE]
        );
    }

    public function test_failures_back_off_and_are_visible(): void
    {
        $postId = self::factory()->post->create(['post_status' => 'publish']);
        self::endRequest();
        $this->cloud->failWith(503, '{"success":false,"message":"Internal server error during nodes sync"}');

        $started = time();
        self::runQueue();

        $waiting = self::jobsOf(CloudPostUpsertJob::TYPE);
        $this->assertCount(1, $waiting);
        $this->assertSame(1, $waiting[0]['attempts']);
        $this->assertGreaterThanOrEqual($started + 60, strtotime($waiting[0]['run_after'] . ' UTC'), 'Backoff.');
        $this->assertStringContainsString('quelora_cloud_unavailable: http_503', (string) $waiting[0]['last_error']);

        $this->logIn('administrator');
        $sync = $this->body($this->call('GET', '/cloud/status'))['sync'];
        $this->assertNull($sync['paused']);
        $this->assertSame(1, $sync['retrying']);
        $jobs = $this->body($this->call('GET', '/jobs'));
        $this->assertSame(1, $jobs['cloudSync']['jobs'][CloudPostUpsertJob::TYPE]['retrying']);
        $entry = array_values(array_filter(
            $jobs['jobs'],
            static fn (array $job): bool => CloudPostUpsertJob::TYPE === $job['key']
        ))[0];
        $this->assertSame('failed', $entry['lastLog']['status']);
        $this->assertTrue($entry['readOnly']);
        $logs = $this->body($this->call('GET', '/jobs/logs', null, ['jobName' => CloudPostUpsertJob::TYPE]));
        $this->assertStringContainsString('http_503', $logs['logs'][0]['error']['message']);

        // "Run now" retries at once; the cloud is back.
        $this->cloud->recover();
        $this->assertSame(200, $this->call('POST', '/jobs/' . CloudPostUpsertJob::TYPE . '/trigger')->get_status());
        self::runQueue();
        $this->assertArrayHasKey(self::entity($postId), $this->cloud->nodes);
        $this->assertSame([], self::jobsOf(CloudPostUpsertJob::TYPE));
    }

    public function test_too_many_requests_waits_for_retry_after(): void
    {
        self::factory()->post->create(['post_status' => 'publish']);
        self::endRequest();
        $this->cloud->failWith(429, '{"success":false,"error":"Too many requests"}', ['Retry-After' => '900']);

        $started = time();
        self::runQueue();

        $waiting = self::jobsOf(CloudPostUpsertJob::TYPE);
        $this->assertGreaterThanOrEqual($started + 900, strtotime($waiting[0]['run_after'] . ' UTC'));
        $this->assertStringContainsString('http_429', (string) $waiting[0]['last_error']);
    }

    public function test_a_refused_key_pauses_the_cloud_jobs_until_the_site_connects_again(): void
    {
        $first = self::factory()->post->create(['post_status' => 'publish']);
        self::endRequest();
        $second = self::factory()->post->create(['post_status' => 'publish']);
        $userId = self::factory()->user->create(['role' => 'subscriber']);
        self::endRequest();
        $this->queueJob(PostBackfillJob::TYPE);
        $this->cloud->revokeKey();

        self::runQueue();

        $this->assertCount(1, $this->cloud->requests, 'One refused call; the other cloud jobs wait.');
        $this->assertSame(
            [1, 0],
            array_column(self::jobsOf(CloudPostUpsertJob::TYPE), 'attempts')
        );
        $this->assertSame(0, self::jobsOf(CloudProfileUpsertJob::TYPE)[0]['attempts']);
        $this->logIn('administrator');
        $sync = $this->body($this->call('GET', '/cloud/status'))['sync'];
        $this->assertSame('http_403', $sync['paused']['code']);
        $this->assertSame('site_key_revoked', $sync['paused']['cloudCode']);
        $this->assertSame($sync, $this->body($this->call('GET', '/jobs'))['cloudSync']);

        $this->assertSame([], self::jobsOf(PostBackfillJob::TYPE), 'The other jobs run meanwhile.');

        // A new key (connecting again) lifts the pause.
        $this->cloud->revokeKey(false);
        $this->assertSame(
            200,
            $this->call('POST', '/cloud/connect', ['connectionString' => MockCloud::v2String()])->get_status()
        );
        $this->assertNull($this->body($this->call('GET', '/cloud/status'))['sync']['paused']);
        $this->call('POST', '/jobs/' . CloudPostUpsertJob::TYPE . '/trigger');
        self::runQueue();

        $this->assertArrayHasKey(self::entity($first), $this->cloud->nodes);
        $this->assertArrayHasKey(self::entity($second), $this->cloud->nodes);
        $this->assertArrayHasKey(AuthorId::fromUserId($userId), $this->cloud->profiles);
    }

    public function test_a_connection_test_whose_key_passes_lifts_the_pause(): void
    {
        $this->cloud->revokeKey();
        self::factory()->post->create(['post_status' => 'publish']);
        self::endRequest();
        self::runQueue();
        $this->logIn('administrator');
        $this->assertNotNull($this->body($this->call('GET', '/cloud/status'))['sync']['paused']);

        $this->call('POST', '/cloud/test');
        $this->assertNotNull($this->body($this->call('GET', '/cloud/status'))['sync']['paused'], 'Still refused.');

        $this->cloud->revokeKey(false);
        $this->call('POST', '/cloud/test');
        $this->assertNull($this->body($this->call('GET', '/cloud/status'))['sync']['paused']);
    }

    public function test_enabling_a_post_type_sends_its_posts(): void
    {
        register_post_type('quelora_product', ['public' => true]);
        $product = self::factory()->post->create(['post_status' => 'publish', 'post_type' => 'quelora_product']);
        $post = self::factory()->post->create(['post_status' => 'publish']);
        self::endRequest();
        self::runQueue();
        $this->assertArrayNotHasKey(self::entity($product), $this->cloud->nodes);

        update_option(OptionNames::POST_TYPES, ['post', 'page', 'quelora_product']);
        $this->assertSame(
            [CloudBackfillJob::payload(CloudBackfillJob::POSTS, 0, ['quelora_product'], false)],
            array_column(self::jobsOf(CloudBackfillJob::TYPE), 'payload')
        );
        $this->assertNotSame([], self::jobsOf(PostBackfillJob::TYPE), 'The entity map follows too.');
        $this->cloud->requests = [];
        self::runQueue();

        $this->assertArrayHasKey(self::entity($product), $this->cloud->nodes);
        $this->assertSame([['post-' . $product]], array_map(
            static fn (array $request): array => array_column(
                (array) (json_decode((string) $request['body'], true)['items'] ?? []),
                'nodeId'
            ),
            $this->cloud->requestsTo('/nodes/batch-upsert')
        ), 'Only the new type\'s posts.');
        $this->assertArrayHasKey(self::entity($post), $this->cloud->nodes);
    }

    public function test_the_backfill_sends_every_post_and_user_in_batches(): void
    {
        // Created without the cloud hooks, as before a switch: the backfill alone sends them.
        $hooks = self::cloudHooks();
        $this->assertNotNull($hooks);
        remove_action('wp_after_insert_post', [$hooks, 'onSaved'], 20);
        remove_action('user_register', [$hooks, 'onUserChanged']);
        $posts = self::factory()->post->create_many(CloudSyncJobs::BATCH + 2, ['post_status' => 'publish']);
        $draft = self::factory()->post->create(['post_status' => 'draft']);
        $users = self::factory()->user->create_many(3, ['role' => 'subscriber']);
        $this->logIn('administrator');
        self::endRequest();
        $this->assertSame([], self::jobsOf(CloudPostUpsertJob::TYPE));

        $this->assertSame(200, $this->call('POST', '/jobs/' . CloudBackfillJob::TYPE . '/trigger')->get_status());
        self::runQueue();

        foreach ($posts as $postId) {
            $this->assertArrayHasKey(self::entity($postId), $this->cloud->nodes);
        }
        $this->assertArrayNotHasKey(self::entity($draft), $this->cloud->nodes);
        foreach ($users as $userId) {
            $this->assertArrayHasKey(AuthorId::fromUserId($userId), $this->cloud->profiles);
        }
        foreach ($this->cloud->requestsTo('/batch-upsert') as $request) {
            $items = (array) (json_decode((string) $request['body'], true)['items'] ?? []);
            $this->assertLessThanOrEqual(CloudSyncJobs::BATCH, count($items));
        }
        $this->assertGreaterThanOrEqual(2, count($this->cloud->requestsTo('/nodes/batch-upsert')));
    }

    public function test_the_local_maintenance_of_the_frozen_tables_waits(): void
    {
        // Stage 5.5: also the e-mails queued before the switch (the cloud sends now, D106) and the native import.
        $types = [ActivityPurgeJob::TYPE, NotificationEmailJob::TYPE, NativeImportJob::TYPE];
        foreach ($types as $type) {
            $this->queueJob($type);
        }

        self::runQueue();

        foreach ($types as $type) {
            $this->assertSame(0, self::jobsOf($type)[0]['attempts'] ?? null, $type . ' is paused in cloud mode.');
        }
    }

    public function test_a_job_queued_in_cloud_mode_calls_nothing_after_a_switch_back_to_local(): void
    {
        self::factory()->post->create(['post_status' => 'publish']);
        self::endRequest();
        update_option(OptionNames::MODE, 'local');

        self::runQueue();

        $this->assertSame([], $this->cloud->requests);
        $this->assertSame([], self::jobsOf(CloudPostUpsertJob::TYPE), 'Done, without effect.');
    }

    /**
     * Queues a job as the plugin does.
     */
    private function queueJob(string $type): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a test's write to the plugin's own queue.
        $wpdb->insert($wpdb->prefix . 'quelora_jobs', [
            '_id' => substr(hash('sha256', uniqid('', true)), 0, 24),
            'type' => $type,
            'payload' => '{}',
            'status' => 'pending',
            'attempts' => 0,
            'max_attempts' => 5,
            'run_after' => gmdate('Y-m-d H:i:s', time() - 1) . '.000',
            'created_at' => gmdate('Y-m-d H:i:s') . '.000',
            'updated_at' => gmdate('Y-m-d H:i:s') . '.000',
        ]);
    }

    /**
     * The local post of an entity, as stored.
     *
     * @return array<string, mixed>|null
     */
    private function localPost(string $entity): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a test's read of the plugin's own table.
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE entity = %s',
            $wpdb->prefix . 'quelora_posts',
            $entity
        ), ARRAY_A);

        return is_array($row) ? $row : null;
    }

    private function tablePrefix(): string
    {
        global $wpdb;

        return $wpdb->prefix;
    }
}
