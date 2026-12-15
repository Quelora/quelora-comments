<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud;

use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\CloudServices;
use Quelora\Comments\Cloud\Export\ExportStorage;
use Quelora\Comments\Cloud\LocalApiGate;
use Quelora\Comments\Cloud\Migration\CloudMigration;
use Quelora\Comments\Cloud\Migration\CommunityFingerprint;
use Quelora\Comments\Cloud\ModeSwitchFailure;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Integration\Cloud\Export\ExportSeed;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The move to Quelora Cloud and back (stage 5.7, specs/cloud-mode.md §6.5, decision D96) through the loaded plugin's
 * routes, its export on the job queue and the mock cloud:
 *
 * - the steps (start, export, connect and test, upload, switch) with the pre-flight checklist at each one; the upload
 *   sends the real package to the mock cloud's migration routes, which check its SHA-256 and import it;
 * - in cloud mode the widget and the admin point at the cloud, the site's own public API is closed, and no local
 *   community data is written (the fingerprint of everything the package carries does not change), while the entity
 *   map follows new posts;
 * - back in local mode (acknowledging that the cloud's data is not imported, stage 5.8) the local data is exactly what
 *   it was and the public API answers again;
 * - changes after the export, cancelling, the refusals and the capability.
 */
final class MigrationFlowTest extends CloudSyncTestCase
{
    /** Far in the future: the fingerprint covers every post. */
    private const ALL_POSTS = 4102444800000;

    public function set_up(): void
    {
        parent::set_up();
        update_option(OptionNames::MODE, CloudMode::LOCAL);
        delete_option(OptionNames::CLOUD_MIGRATION);
        ExportStorage::forSite()->removeAll();
        self::loadPlugin();
        global $wpdb;
        ExportSeed::insert($wpdb);
        // The cloud imports in the job that completes the upload, and imports everything.
        $this->cloud->migration->polls = 0;
        $this->cloud->migration->report = [
            'collections' => [
                'comments' => ['inserted' => 4, 'updated' => 0, 'unchanged' => 0, 'removed' => 0, 'skipped' => 0],
            ],
            'skipped' => [],
            'notImported' => [],
            'warnings' => [],
            'settings' => ['applied' => [], 'keptCloud' => []],
        ];
        $this->cloud->requests = [];
    }

    public function tear_down(): void
    {
        ExportStorage::forSite()->removeAll();
        parent::tear_down();
    }

    public function test_the_move_to_the_cloud_and_back(): void
    {
        $this->logIn('administrator');
        $fresh = $this->migration();
        $this->assertSame(CloudMode::LOCAL, $fresh['mode']);
        $this->assertSame(CloudMigration::STEP_START, $fresh['step']);
        $this->assertSame(
            ['not_migrating', 'export_missing', 'connection_untested'],
            $fresh['switchToCloud']['blockers'],
            'Connected (the test case connects) but neither moving, exported nor tested.'
        );

        // 1. Start: local → migrating; visitors still use the site's own API.
        $this->assertSame(200, $this->call('POST', '/cloud/migration')->get_status());
        $this->assertSame(CloudMode::MIGRATING, $this->mode());
        $comment = $this->publicCall('POST', '/comments/' . self::entityOf() . '/comment');
        $this->assertNotSame(503, $comment->get_status());
        $refused = $this->call('POST', '/cloud/export');
        $this->assertSame(409, $refused->get_status(), 'Only the migration exports while the site moves.');
        $this->assertSame('migrating', $this->body($refused)['code']);

        // 2. Export, on the queue.
        $this->assertSame(202, $this->call('POST', '/cloud/migration/export')->get_status());
        $exported = $this->runExport();
        $package = $exported['export']['package'];
        $this->assertIsArray($package);
        $this->assertStringContainsString('action=quelora_comments_export_download', $package['downloadUrl']);
        $this->assertSame(CloudMigration::STEP_CONNECT, $exported['step']);
        $this->assertSame(['pass'], $this->statuses($exported, 'export_current'), 'Nothing changed since.');
        $this->assertSame([CloudMigration::UPLOAD_NEEDED], $this->codes($exported, 'handover'));

        // 3. Test the connection.
        $this->assertSame(200, $this->call('POST', '/cloud/test')->get_status());
        $this->assertSame(CloudMigration::STEP_UPLOAD, $this->migration()['step']);

        // 4. Upload: the package goes to the cloud from the queue, and the cloud's import is the hand-over.
        $this->cloud->requests = [];
        $queued = $this->call('POST', '/cloud/migration/upload');
        $this->assertSame(202, $queued->get_status(), (string) wp_json_encode($this->body($queued)));
        $this->assertSame('running', $this->body($queued)['upload']['status']);
        $this->assertSame(
            'upload_running',
            $this->body($this->call('POST', '/cloud/migration/upload'))['code'],
            'One upload at a time.'
        );
        self::runQueue();
        $uploaded = $this->migration();
        $base = '/client/' . $this->siteCid . '/migration/imports';
        $this->assertSame(['POST ' . $base, 'PUT ' . $base . '/' . $uploaded['upload']['importId'] . '/chunk',
            'POST ' . $base . '/' . $uploaded['upload']['importId'] . '/complete',
            'GET ' . $base . '/' . $uploaded['upload']['importId']], $this->cloudCalls());
        $this->assertSame('done', $uploaded['upload']['status'], (string) wp_json_encode($uploaded['upload']));
        $this->assertSame($package['size'], $uploaded['upload']['received']);
        $this->assertSame(4, $uploaded['upload']['report']['collections']['comments']['inserted']);
        $this->assertSame($package['sha256'], $uploaded['migration']['handover']['sha256']);
        $this->assertSame($uploaded['upload']['importId'], $uploaded['migration']['handover']['importId']);
        $ready = $uploaded;
        $this->assertSame(['allowed' => true, 'blockers' => [], 'warnings' => []], $ready['switchToCloud']);
        $this->assertSame(CloudMigration::STEP_SWITCH, $ready['step']);
        $this->assertSame(
            $ready['switchToCloud'],
            $this->body($this->call('GET', '/cloud/status'))['switchToCloud'],
            'The Cloud tab\'s status says the same.'
        );

        // 5. Switch.
        $this->cloud->requests = [];
        $before = self::fingerprint();
        $since = (int) floor(microtime(true) * 1000);
        $beforeSince = self::fingerprint($since);
        $switched = $this->call('POST', '/cloud/mode', ['mode' => 'cloud']);
        $this->assertSame(200, $switched->get_status(), (string) wp_json_encode($this->body($switched)));
        $this->assertSame(CloudMode::CLOUD, $this->mode());
        $this->assertSame(['GET /user/clients', 'PUT /client/update-cid'], $this->cloudCalls());
        $this->assertNull($this->body($switched)['step']);
        self::loadPlugin();

        // The widget and the admin point at the cloud.
        $this->assertSame(MockCloud::PUBLIC_API, self::services()->widget('test')->apiUrl());
        $this->cloud->requests = [];
        $this->assertSame(200, $this->call('GET', '/client/posts', null, ['cid' => 'local'])->get_status());
        $this->assertSame(['GET /client/posts'], $this->cloudCalls());
        $this->call('PATCH', '/client/comments/' . ExportSeed::COMMENT_VISIBLE . '/hide', ['cid' => 'local']);

        // The site's own public API is closed; nothing local is written.
        $write = $this->publicCall('POST', '/comments/' . self::entityOf() . '/comment', ['text' => 'Late']);
        $this->assertSame(503, $write->get_status());
        $this->assertSame(['error' => ['message' => LocalApiGate::MESSAGE, 'status' => 503]], $write->get_data());
        $this->assertSame('no-store', $write->get_headers()['Cache-Control'] ?? null);
        $this->assertSame(503, $this->publicCall('GET', '/posts/' . self::entityOf() . '/thread')->get_status());
        $this->assertSame(200, $this->publicCall('GET', '/health')->get_status());
        wp_trash_post((int) self::factory()->post->create(['post_status' => 'publish']));
        $newPost = (int) self::factory()->post->create(['post_status' => 'publish']);
        self::endRequest();
        $this->assertSame($beforeSince, self::fingerprint($since), 'No community data written in cloud mode (D96).');
        $this->assertSame(
            $newPost,
            (int) $this->postColumn(self::entity($newPost), 'wp_post_id'),
            'The entity map follows new posts.'
        );

        // Back: the cloud's data is not imported (stage 5.8); it must be acknowledged.
        $this->assertSame(
            ['allowed' => true, 'blockers' => [], 'warnings' => [CloudMigration::CLOUD_DATA_NOT_IMPORTED]],
            $this->migration()['switchToLocal']
        );
        $this->cloud->requests = [];
        $unacknowledged = $this->call('POST', '/cloud/mode', ['mode' => 'local']);
        $this->assertSame(409, $unacknowledged->get_status());
        $this->assertSame(
            ['code' => 'acknowledgement_needed', 'warnings' => [CloudMigration::CLOUD_DATA_NOT_IMPORTED]],
            array_intersect_key($this->body($unacknowledged), ['code' => 1, 'warnings' => 1])
        );
        $this->assertSame(CloudMode::CLOUD, $this->mode());
        $back = $this->call('POST', '/cloud/mode', [
            'mode' => 'local',
            'acknowledge' => [CloudMigration::CLOUD_DATA_NOT_IMPORTED],
        ]);
        $this->assertSame(200, $back->get_status());
        $this->assertSame([], $this->cloud->requests, 'Going back calls nothing.');
        $this->assertNotNull($this->body($back)['migration']['returnedAt']);
        self::loadPlugin();

        // Local mode on the local data as it was: nothing lost, the API answers again.
        $this->assertSame($beforeSince, self::fingerprint($since));
        $this->assertNotSame($before, self::fingerprint(), 'Only the entity map grew (the new post).');
        $this->assertNull(self::services()->widget('test')->apiUrl());
        $comment = $this->publicCall('POST', '/comments/' . self::entityOf() . '/comment');
        $this->assertNotSame(503, $comment->get_status());
        $this->assertNotSame(503, $this->publicCall('GET', '/posts/' . self::entityOf() . '/thread')->get_status());
    }

    public function test_changes_after_the_export_need_an_acknowledgement(): void
    {
        $this->readyToSwitch();
        global $wpdb;
        // A member took back a like after the export started.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a test's write into the plugin's own table.
        $deleted = $wpdb->delete($wpdb->prefix . 'quelora_profile_likes', ['_id' => '6a0000000000000000001001']);
        $this->assertSame(1, $deleted);

        $migration = $this->migration();
        $this->assertSame(['warn'], $this->statuses($migration, 'export_current'));
        $this->assertSame([CloudMigration::EXPORT_OUTDATED], $migration['switchToCloud']['warnings']);

        $refused = $this->call('POST', '/cloud/mode', ['mode' => 'cloud']);
        $this->assertSame(409, $refused->get_status());
        $this->assertSame([CloudMigration::EXPORT_OUTDATED], $this->body($refused)['warnings']);
        $this->assertSame(CloudMode::MIGRATING, $this->mode());

        $switched = $this->call('POST', '/cloud/mode', [
            'mode' => 'cloud',
            'acknowledge' => [CloudMigration::EXPORT_OUTDATED],
        ]);
        $this->assertSame(200, $switched->get_status());
        $this->assertSame(CloudMode::CLOUD, $this->mode());
    }

    public function test_a_blocked_switch_says_why_and_changes_nothing(): void
    {
        $this->logIn('administrator');
        $this->call('POST', '/cloud/migration');

        $refused = $this->call('POST', '/cloud/mode', ['mode' => 'cloud']);

        $this->assertSame(409, $refused->get_status());
        $body = $this->body($refused);
        $this->assertSame('blocked', $body['code']);
        $this->assertSame(['export_missing', 'connection_untested'], $body['blockers']);
        $this->assertCount(2, $body['messages']);
        $this->assertSame(CloudMode::MIGRATING, $this->mode());
        $this->assertSame([], $this->cloud->requests);
        $this->assertSame(400, $this->call('POST', '/cloud/mode', ['mode' => 'migrating'])->get_status());
        $this->assertSame(
            'not_cloud',
            $this->body($this->call('POST', '/cloud/mode', ['mode' => 'local']))['code'],
            'A move in progress is cancelled, not switched back.'
        );
    }

    public function test_a_cloud_that_refuses_the_login_values_leaves_the_site_migrating(): void
    {
        $this->readyToSwitch();
        $this->cloud->failWith(403, '{"success":false,"code":"site_key_scope","message":"Wrong client"}');

        $refused = $this->call('POST', '/cloud/mode', ['mode' => 'cloud']);

        $this->assertSame(502, $refused->get_status());
        $this->assertSame(
            ['code' => ModeSwitchFailure::CLOUD_SETTINGS, 'cloudCode' => 'http_403'],
            array_intersect_key($this->body($refused), ['code' => 1, 'cloudCode' => 1])
        );
        $this->assertSame(CloudMode::MIGRATING, $this->mode());
    }

    public function test_cancelling_and_the_refusals(): void
    {
        $this->logIn('administrator');
        $this->assertSame('not_migrating', $this->body($this->call('DELETE', '/cloud/migration'))['code']);
        $this->assertSame('not_migrating', $this->body($this->call('POST', '/cloud/migration/export'))['code']);
        $this->assertSame('not_migrating', $this->body($this->call('POST', '/cloud/migration/upload'))['code']);
        $this->assertSame(404, $this->call('POST', '/cloud/migration/handover')->get_status(), 'WP-CLI only.');
        $this->call('POST', '/cloud/migration');
        $this->assertSame('not_local', $this->body($this->call('POST', '/cloud/migration'))['code']);
        $this->assertSame('export_missing', $this->body($this->call('POST', '/cloud/migration/upload'))['code']);
        $this->assertSame(
            'not_local',
            $this->body($this->call('DELETE', '/cloud/connect'))['code'],
            'Disconnect waits for local mode.'
        );

        $cancelled = $this->call('DELETE', '/cloud/migration');
        $this->assertSame(200, $cancelled->get_status());
        $this->assertSame(CloudMode::LOCAL, $this->mode());
        $this->assertNull($this->body($cancelled)['migration']);
        $this->assertSame([], $this->cloud->requests);
    }

    public function test_only_administrators_reach_the_routes(): void
    {
        $routes = [
            ['GET', '/cloud/migration'],
            ['POST', '/cloud/migration'],
            ['POST', '/cloud/migration/export'],
            ['POST', '/cloud/migration/upload'],
            ['DELETE', '/cloud/migration'],
            ['POST', '/cloud/mode'],
        ];
        foreach (['editor', 'author', 'subscriber'] as $role) {
            $this->logIn($role);
            foreach ($routes as [$method, $path]) {
                $this->assertSame(403, $this->call($method, $path, [])->get_status(), "{$role} {$method} {$path}");
            }
        }
        $this->assertSame(CloudMode::LOCAL, $this->mode());
        $this->assertNull(get_option(OptionNames::CLOUD_MIGRATION, null));
    }

    /**
     * Starts, exports, tests and uploads: the switch is allowed.
     */
    private function readyToSwitch(): void
    {
        $this->logIn('administrator');
        $this->call('POST', '/cloud/migration');
        $this->call('POST', '/cloud/migration/export');
        $this->runExport();
        $this->call('POST', '/cloud/test');
        $this->call('POST', '/cloud/migration/upload');
        self::runQueue();
        $this->assertTrue($this->migration()['switchToCloud']['allowed']);
        $this->cloud->requests = [];
    }

    /**
     * Runs the queue, as WP-Cron does, until the migration's export settles; returns the migration.
     *
     * @return array<string, mixed>
     */
    private function runExport(): array
    {
        for ($round = 0; $round < 20; ++$round) {
            self::runQueue();
            $migration = $this->migration();
            if ('running' !== $migration['export']['status']) {
                $this->assertSame('done', $migration['export']['status']);

                return $migration;
            }
        }
        $this->fail('The export did not finish.');
    }

    /**
     * GET /cloud/migration.
     *
     * @return array<string, mixed>
     */
    private function migration(): array
    {
        $response = $this->call('GET', '/cloud/migration');
        $this->assertSame(200, $response->get_status());

        return $this->body($response);
    }

    /**
     * The statuses of a check of the checklist.
     *
     * @param array<string, mixed> $migration
     * @return list<string>
     */
    private function statuses(array $migration, string $id): array
    {
        $found = [];
        foreach ($migration['checks'] as $check) {
            if ($id === $check['id']) {
                $found[] = $check['status'];
            }
        }

        return $found;
    }

    /**
     * The codes of a check of the checklist.
     *
     * @param array<string, mixed> $migration
     * @return list<string|null>
     */
    private function codes(array $migration, string $id): array
    {
        $found = [];
        foreach ($migration['checks'] as $check) {
            if ($id === $check['id']) {
                $found[] = $check['code'];
            }
        }

        return $found;
    }

    /**
     * A request to the site's own public API, as a page's widget sends it.
     *
     * @param array<string, mixed>|null $body
     */
    private function publicCall(string $method, string $path, ?array $body = null): WP_REST_Response
    {
        $request = new WP_REST_Request($method, '/quelora/v1' . $path);
        $request->set_header('X-Client-Id', (new ClientId(new WordPressOptionStore()))->current());
        if (null !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }

        return rest_do_request($request);
    }

    private function mode(): string
    {
        return (new CloudMode(new WordPressOptionStore()))->current();
    }

    /**
     * The fingerprint of the community data (CommunityFingerprint), over the posts created before `$since`.
     */
    private static function fingerprint(int $since = self::ALL_POSTS): string
    {
        global $wpdb;

        return (new CommunityFingerprint($wpdb, new TableRegistry($wpdb->prefix), new WordPressOptionStore()))
            ->of($since);
    }

    /**
     * The seeded post's entity.
     */
    private static function entityOf(): string
    {
        return '6a0000000000000000000e01';
    }

    /**
     * A column of the posts row of an entity.
     */
    private function postColumn(string $entity, string $column): ?string
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a test's read of the plugin's own table.
        $value = $wpdb->get_var($wpdb->prepare(
            'SELECT %i FROM %i WHERE entity = %s',
            $column,
            $wpdb->prefix . 'quelora_posts',
            $entity
        ));

        return null === $value ? null : (string) $value;
    }

    /**
     * The cloud objects as the plugin builds them.
     */
    private static function services(): CloudServices
    {
        $options = new WordPressOptionStore();

        return Plugin::cloudServices($options, new SecretCipher(new WordPressKeySource()), new ClientId($options));
    }
}
