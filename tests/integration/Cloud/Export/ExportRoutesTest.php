<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud\Export;

use Quelora\Comments\Cloud\Export\CloudExport;
use Quelora\Comments\Cloud\Export\ExportDownload;
use Quelora\Comments\Cloud\Export\ExportJob;
use Quelora\Comments\Cloud\Export\ExportRunStore;
use Quelora\Comments\Cloud\Export\ExportServices;
use Quelora\Comments\Cloud\Export\ExportStorage;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;

/**
 * The export's admin routes (specs/cloud-mode.md §3.2): administrators only, refused in cloud mode and while an
 * export runs, cancel and retry, the job's progress, and the expiry of a package.
 */
final class ExportRoutesTest extends ExportTestCase
{
    private const ROUTES = [
        ['GET', '/cloud/export'],
        ['POST', '/cloud/export'],
        ['POST', '/cloud/export/retry'],
        ['DELETE', '/cloud/export'],
    ];

    public function test_other_roles_and_visitors_are_refused(): void
    {
        foreach (['editor', 'author', null] as $role) {
            null === $role ? wp_set_current_user(0) : $this->logIn($role);
            foreach (self::ROUTES as [$method, $path]) {
                $status = $this->call($method, $path)->get_status();
                $this->assertContains($status, [401, 403], "{$method} {$path} as " . ($role ?? 'a visitor'));
            }
        }
        $this->assertFalse(get_option(OptionNames::EXPORT), 'Nothing started.');
    }

    public function test_the_web_server_is_named_from_wordpresss_own_detection(): void
    {
        $globals = ['is_apache', 'is_IIS', 'is_iis7', 'is_nginx'];
        $saved = array_map(static fn (string $name): mixed => $GLOBALS[$name] ?? null, $globals);
        $servers = [];
        try {
            $cases = [[true, false, false, false], [false, false, true, false], [false, false, false, true]];
            foreach ($cases as $flags) {
                foreach ($globals as $index => $name) {
                    $GLOBALS[$name] = $flags[$index];
                }
                $servers[] = ExportStorage::webServer();
            }
            foreach ($globals as $name) {
                $GLOBALS[$name] = false;
            }
            $servers[] = ExportStorage::webServer();
        } finally {
            foreach ($globals as $index => $name) {
                $GLOBALS[$name] = $saved[$index];
            }
        }

        $this->assertSame(['apache', 'iis', 'nginx', 'other'], $servers);
    }

    public function test_an_idle_site_reports_no_export(): void
    {
        $this->logIn('administrator');

        $state = $this->state();

        $this->assertSame('idle', $state['status']);
        $this->assertTrue($state['available']);
        $this->assertFalse($state['outsideWebRoot']);
        $this->assertSame(404, $this->call('DELETE', '/cloud/export')->get_status());
        $retry = $this->call('POST', '/cloud/export/retry');
        $this->assertSame(409, $retry->get_status());
        $this->assertSame('not_failed', $this->body($retry)['code']);
    }

    public function test_a_site_in_cloud_mode_cannot_export(): void
    {
        update_option(OptionNames::MODE, 'cloud');
        $this->logIn('administrator');

        $response = $this->call('POST', '/cloud/export');

        $this->assertSame(409, $response->get_status());
        $this->assertSame('not_local', $this->body($response)['code']);
        $this->assertFalse($this->state()['available']);
    }

    public function test_a_site_that_is_migrating_exports_from_the_migration_only(): void
    {
        update_option(OptionNames::MODE, 'migrating');
        $this->logIn('administrator');

        $refused = $this->call('POST', '/cloud/export');

        $this->assertSame(409, $refused->get_status());
        $this->assertSame('migrating', $this->body($refused)['code']);
        $this->assertSame([], self::jobs('pending'));
    }

    public function test_a_second_start_while_running_is_refused_and_cancel_removes_the_files(): void
    {
        $this->logIn('administrator');
        $started = $this->body($this->call('POST', '/cloud/export'));
        $this->assertSame('running', $started['export']['status']);
        $this->assertSame(0, $started['export']['progress']['done']);
        $this->assertCount(1, self::jobs('pending'), 'One job queued, run soon by WP-Cron.');

        $again = $this->call('POST', '/cloud/export');
        $this->assertSame(409, $again->get_status());
        $this->assertSame('export_running', $this->body($again)['code']);

        $run = self::storedRun();
        $this->assertNotNull($run);
        $folder = dirname(ExportStorage::forSite()->path($run->directory, 'index.php'));
        $this->assertDirectoryExists($folder);
        $cancelled = $this->call('DELETE', '/cloud/export');
        $this->assertSame(200, $cancelled->get_status());
        $this->assertSame('idle', $this->body($cancelled)['export']['status']);
        $this->assertDirectoryDoesNotExist($folder);

        // The cancelled export's queued job does nothing, and a new export may start at once.
        do_action(JobScheduler::RUN_HOOK);
        $this->assertDirectoryDoesNotExist($folder);
        $this->assertSame('idle', $this->state()['status']);
        $this->assertSame(202, $this->call('POST', '/cloud/export')->get_status());
    }

    public function test_a_finished_export_shows_its_package_and_expires_after_seven_days(): void
    {
        $state = $this->exportAll();

        $this->assertSame('done', $state['status']);
        $this->assertSame($state['progress']['total'], $state['progress']['done']);
        $this->assertStringContainsString('action=quelora_comments_export_download', $state['package']['downloadUrl']);
        $this->assertStringContainsString('_wpnonce=', $state['package']['downloadUrl']);
        // A plain URL for a link's href, not HTML-escaped: `&amp;` would hide the nonce (found by task 5.9's e2e).
        $this->assertStringNotContainsString('&amp;', $state['package']['downloadUrl']);
        parse_str((string) wp_parse_url($state['package']['downloadUrl'], PHP_URL_QUERY), $query);
        $this->assertSame(1, wp_verify_nonce((string) ($query['_wpnonce'] ?? ''), ExportDownload::ACTION));
        $name = '/^quelora-export-[a-z0-9.-]+-\d{8}-\d{6}\.zip$/';
        $this->assertMatchesRegularExpression($name, $state['package']['file']);
        $next = wp_next_scheduled(ExportServices::EXPIRE_HOOK);
        $this->assertNotFalse($next);
        $this->assertGreaterThan(time() + CloudExport::KEEP_MS / 1000 - 120, $next);

        // Seven days later.
        $path = self::packagePath();
        $run = self::storedRun();
        $this->assertNotNull($run);
        $run->finishedAt = (int) $run->finishedAt - CloudExport::KEEP_MS - 1;
        (new ExportRunStore(new WordPressOptionStore()))->save($run);
        do_action(ExportServices::EXPIRE_HOOK);

        $this->assertFileDoesNotExist($path);
        $this->assertSame('idle', $this->state()['status']);
    }

    /**
     * The export's jobs with a status.
     *
     * @return list<string>
     */
    private static function jobs(string $status): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a test's read of the plugin's own queue.
        return array_map('strval', (array) $wpdb->get_col($wpdb->prepare(
            'SELECT _id FROM %i WHERE type = %s AND status = %s',
            $wpdb->prefix . 'quelora_jobs',
            ExportJob::TYPE,
            $status
        )));
    }
}
