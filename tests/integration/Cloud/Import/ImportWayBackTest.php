<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud\Import;

use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Export\Manifest;
use Quelora\Comments\Cloud\Migration\CloudMigration;
use Quelora\Comments\Cloud\Migration\MigrationState;
use Quelora\Comments\Cloud\Migration\MigrationStore;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Cloud\MockCloudHttp;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;

/**
 * The way back from cloud mode (specs/cloud-mode.md §6.5): an import of a package made after the switch ends in local
 * mode with no acknowledgement; one made before it leaves the site in cloud mode, the warning still to accept; while
 * an import writes, neither switch happens and no other import starts. Also the refusals of a package.
 */
final class ImportWayBackTest extends ImportTestCase
{
    /** The switch to cloud mode, an hour before the test. */
    private int $switchedAt = 0;

    public function set_up(): void
    {
        parent::set_up();
        self::emptyCommunity();
    }

    public function test_an_import_newer_than_the_switch_brings_the_site_back(): void
    {
        $this->inCloudMode();
        $package = $this->cloudPackage(['comments' => [self::comment()]]);

        $ready = $this->checked($package);
        $this->assertSame('ready', $ready['status']);
        $confirmed = $this->call('POST', '/cloud/import/confirm', ['users' => 'unlinked']);
        $this->assertSame(202, $confirmed->get_status());

        // While it writes: no switch, no other import.
        $migration = $this->body($this->call('GET', '/cloud/migration'));
        $this->assertSame(['import_running'], $migration['switchToLocal']['blockers']);
        $blocked = $this->call('POST', '/cloud/mode', [
            'mode' => 'local',
            'acknowledge' => [CloudMigration::CLOUD_DATA_NOT_IMPORTED],
        ]);
        $this->assertSame(409, $blocked->get_status());
        $this->assertSame(['import_running'], $this->body($blocked)['blockers']);
        $other = $this->call('POST', '/cloud/import', ['size' => 10, 'name' => 'other.zip']);
        $this->assertSame(409, $other->get_status());
        $this->assertSame('import_running', $this->body($other)['code']);

        $done = $this->settleImport();

        $this->assertSame('done', $done['status'], (string) wp_json_encode($done));
        $this->assertTrue($done['report']['switched']);
        $this->assertSame(CloudMode::LOCAL, get_option(OptionNames::MODE));
        $this->assertCount(1, self::snapshot()['comments']);
        $state = (new MigrationStore(new WordPressOptionStore()))->load();
        $this->assertNotNull($state?->imported);
        $this->assertSame($done['id'], $state->imported['id']);
        $this->assertNotNull($state->returnedAt);
    }

    public function test_an_import_older_than_the_switch_leaves_the_warning(): void
    {
        $this->inCloudMode();
        $older = Manifest::time($this->switchedAt - 60_000);

        $done = $this->imported(
            $this->cloudPackage(['comments' => [self::comment()]], ['created_at' => $older])
        );

        $this->assertFalse($done['report']['switched']);
        $this->assertSame('acknowledgement_needed: cloud_data_not_imported', $done['report']['switchError']);
        $this->assertSame(CloudMode::CLOUD, get_option(OptionNames::MODE));
        $this->assertSame(
            [CloudMigration::CLOUD_DATA_NOT_IMPORTED],
            $this->body($this->call('GET', '/cloud/migration'))['switchToLocal']['warnings']
        );
    }

    public function test_staying_in_cloud_mode_on_request(): void
    {
        $this->inCloudMode();

        $done = $this->imported($this->cloudPackage(['comments' => [self::comment()]]), [
            'users' => 'unlinked',
            'switch' => false,
        ]);

        $this->assertFalse($done['report']['switched']);
        $this->assertSame(CloudMode::CLOUD, get_option(OptionNames::MODE));
        $this->assertSame(
            ['allowed' => true, 'blockers' => [], 'warnings' => []],
            $this->body($this->call('GET', '/cloud/migration'))['switchToLocal'],
            'The data is in: the switch needs no acknowledgement.'
        );
    }

    public function test_refused_packages(): void
    {
        $this->logIn('administrator');
        $cases = [
            'direction' => $this->cloudPackage([], ['direction' => 'self-hosted-to-cloud']),
            'schema_version' => $this->cloudPackage([], ['schema_version' => 2]),
            'format' => $this->cloudPackage([], ['format' => 'something-else']),
            'not_zip' => $this->zipless(),
        ];
        foreach ($cases as $code => $path) {
            $state = $this->upload($path);
            $this->assertSame('refused', $state['status'], $code);
            $this->assertSame($code, $state['problem']['code'], $code);
        }

        // A file that does not match its manifest is refused by the check's job; nothing is written.
        $tampered = $this->cloudPackage(['comments' => [self::comment()]], ['collections' => [
            'comments' => ['file' => 'comments.jsonl', 'count' => 1, 'sha256' => str_repeat('0', 64)],
        ]]);
        $refused = $this->checked($tampered);
        $this->assertSame('refused', $refused['status']);
        $this->assertSame('checksum', $refused['problem']['code']);
        $this->assertSame([], self::snapshot()['comments']);
        $notReady = $this->call('POST', '/cloud/import/confirm', ['users' => 'unlinked']);
        $this->assertSame('not_ready', $this->body($notReady)['code']);

        $miscounted = $this->cloudPackage(['comments' => [self::comment()]], ['collections' => [
            'comments' => [
                'file' => 'comments.jsonl',
                'count' => 2,
                'sha256' => hash('sha256', self::comment() . "\n"),
            ],
        ]]);
        $this->assertSame('count', $this->checked($miscounted)['problem']['code']);
    }

    public function test_another_sites_package(): void
    {
        $other = 'QU-AAAAAAAA-BBBBB';
        $package = $this->cloudPackage(['comments' => [self::comment()]], ['site' => ['cid' => $other]]);

        // A site without community data takes the package's client id.
        $ready = $this->checked($package);
        $this->assertSame('ready', $ready['status']);
        $this->assertTrue($ready['package']['adoptsCid']);
        $this->confirmed();
        $this->assertSame($other, get_option(OptionNames::CLIENT_ID));

        // One with data of its own refuses it.
        update_option(OptionNames::CLIENT_ID, 'QU-CCCCCCCC-DDDDD');
        self::reloadPlugin();
        $package = $this->cloudPackage(['comments' => [self::comment()]], ['site' => ['cid' => $other]]);
        $refused = $this->checked($package);
        $this->assertSame('refused', $refused['status']);
        $this->assertSame('cid_mismatch', $refused['problem']['code']);
    }

    public function test_upload_refusals_and_the_users_default(): void
    {
        $this->logIn('administrator');
        $this->assertSame('invalid_size', $this->body($this->call('POST', '/cloud/import', ['size' => 0]))['code']);
        $this->assertSame(
            'too_large',
            $this->body($this->call('POST', '/cloud/import', ['size' => 5_000_000_000]))['code']
        );
        $this->assertSame('not_uploading', $this->body($this->chunk(0, 'x'))['code']);
        $this->assertSame(201, $this->call('POST', '/cloud/import', ['size' => 4])->get_status());
        $this->assertSame('invalid_offset', $this->body($this->chunk(2, 'xx'))['code']);
        $this->assertSame('invalid_offset', $this->body($this->chunk(0, 'xxxxx'))['code']);
        $this->assertSame(200, $this->chunk(0, 'xx')->get_status());
        $this->assertSame('upload_incomplete', $this->body($this->call('POST', '/cloud/import/check'))['code']);
        $this->assertSame(200, $this->call('DELETE', '/cloud/import')->get_status());
        $this->assertSame('idle', $this->importState()['status']);
        $this->assertSame(404, $this->call('DELETE', '/cloud/import')->get_status());

        // While visitors may register, accounts are created unless the administrator says otherwise.
        update_option('users_can_register', 1);
        update_site_option('registration', 'user'); // A network's own setting.
        $ready = $this->checked($this->cloudPackage(['comments' => [self::comment()]]));
        $this->assertFalse($ready['users']['choiceNeeded']);
        $done = $this->confirmed([]);
        $this->assertSame('create', $done['users']['choice']);

        // Migrating: no import.
        update_option(OptionNames::MODE, CloudMode::MIGRATING);
        $this->assertSame('migrating', $this->body($this->call('POST', '/cloud/import', ['size' => 4]))['code']);
    }

    public function test_the_data_comes_back_from_the_cloud_without_a_file(): void
    {
        $cloud = (new MockCloud(time()))->complete()->forSite(self::CID);
        $http = new MockCloudHttp($cloud);
        $http->register();
        try {
            $this->acceptCloudTerms();
            $connected = $this->call('POST', '/cloud/connect', [
                'connectionString' => MockCloud::v2String(MockCloud::KEY_SECRET, self::CID),
            ]);
            $this->assertSame(200, $connected->get_status(), (string) wp_json_encode($this->body($connected)));
            $this->assertSame('not_cloud', $this->body($this->call('POST', '/cloud/import/fetch'))['code']);
            $this->inCloudMode();
            $cloud->migration->package = (string) file_get_contents(
                $this->cloudPackage(['comments' => [self::comment()]])
            );
            $cloud->migration->exportPolls = 0;

            $started = $this->call('POST', '/cloud/import/fetch');
            $this->assertSame(202, $started->get_status(), (string) wp_json_encode($this->body($started)));
            $this->assertSame('fetch_running', $this->body($this->call('POST', '/cloud/import/fetch'))['code']);
            $ready = $this->settleFetch();

            $this->assertSame('ready', $ready['status'], (string) wp_json_encode($ready));
            $this->assertSame(strlen($cloud->migration->package), $ready['size']);
            $done = $this->confirmed();
            $this->assertSame('done', $done['status'], (string) wp_json_encode($done));
            $this->assertTrue($done['report']['switched']);
            $this->assertSame(CloudMode::LOCAL, get_option(OptionNames::MODE));
            $this->assertCount(1, self::snapshot()['comments']);
        } finally {
            $http->unregister();
        }
    }

    public function test_only_administrators_reach_the_routes(): void
    {
        $this->logIn('editor');
        $this->assertSame(403, $this->call('GET', '/cloud/import')->get_status());
        $this->assertSame(403, $this->call('POST', '/cloud/import', ['size' => 4])->get_status());
        $this->assertSame(403, $this->chunk(0, 'xx')->get_status());
        $this->assertSame(403, $this->call('POST', '/cloud/import/fetch')->get_status());
        $this->assertSame(403, $this->call('POST', '/cloud/import/retry')->get_status());
        $this->assertFalse(get_option(OptionNames::IMPORT));
    }

    /**
     * Runs the queue until the download and the check are over.
     *
     * @return array<string, mixed>
     */
    private function settleFetch(): array
    {
        $state = [];
        for ($round = 0; $round < 30; ++$round) {
            do_action(JobScheduler::RUN_HOOK);
            $state = $this->importState();
            $moving = in_array($state['status'], ['fetching', 'checking'], true);
            if (!$moving || null !== ($state['fetch']['problem'] ?? null)) {
                return $state;
            }
            $this->makeJobsDue();
        }
        $this->fail('The download did not settle: ' . wp_json_encode($state));
    }

    /**
     * The site in cloud mode since an hour ago, as the migration left it.
     */
    private function inCloudMode(): void
    {
        $this->switchedAt = (int) floor(microtime(true) * 1000) - 3_600_000;
        $state = new MigrationState('6a0000000000000000009001', $this->switchedAt - 60_000);
        $state->switchedAt = $this->switchedAt;
        (new MigrationStore(new WordPressOptionStore()))->save($state);
        update_option(OptionNames::MODE, CloudMode::CLOUD);
    }

    /**
     * A file that is not a ZIP.
     */
    private function zipless(): string
    {
        $path = (string) wp_tempnam('quelora-import-test.zip');
        $this->temporary[] = $path;
        file_put_contents($path, str_repeat('not a zip ', 50));

        return $path;
    }

    /**
     * A comment document of the cloud.
     */
    private static function comment(): string
    {
        return (string) wp_json_encode([
            '_id' => ['$oid' => '6a0000000000000000003001'],
            'post' => ['$oid' => '6a0000000000000000003002'],
            'entity' => ['$oid' => '6a0000000000000000003003'],
            'profile_id' => ['$oid' => '6a0000000000000000003004'],
            'author' => 'synthetic-cloud-author',
            'text' => 'Written in the cloud',
            'visible' => true,
            'created_at' => ['$date' => ['$numberLong' => '1767323045678']],
            'updated_at' => ['$date' => ['$numberLong' => '1767323045678']],
        ]);
    }
}
