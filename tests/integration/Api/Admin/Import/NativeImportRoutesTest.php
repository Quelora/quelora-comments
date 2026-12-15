<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Import;

use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Integrations\NativeComments\ImportStatus;
use Quelora\Comments\Integrations\NativeComments\NativeImportJob;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;

/**
 * `GET` and `POST /native-import` (task 4.8): the setup wizard's offer to import the native WordPress comments, with
 * the status screen's rules: administrators only, one import at a time, local mode only.
 */
final class NativeImportRoutesTest extends AdminRoutesTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        $wpdb = $GLOBALS['wpdb'];
        // Only the comments and jobs the test makes.
        $wpdb->query($wpdb->prepare('DELETE FROM %i', $wpdb->comments));
        $wpdb->query($wpdb->prepare('DELETE FROM %i', $this->jobsTable()));
    }

    public function tear_down(): void
    {
        delete_option(OptionNames::MODE);
        parent::tear_down();
    }

    public function test_an_administrator_sees_what_is_left_and_queues_the_import_once(): void
    {
        $this->nativeComments(2);
        $this->logIn('administrator');

        $before = $this->body($this->call('GET', '/native-import'));
        $queued = $this->call('POST', '/native-import');
        $again = $this->call('POST', '/native-import');

        $this->assertSame(
            [true, true, ImportStatus::IDLE, 2, 0, 0, 2],
            [
                $before['success'],
                $before['available'],
                $before['state'],
                $before['importable'],
                $before['imported'],
                $before['skipped'],
                $before['remaining'],
            ]
        );
        $this->assertStringContainsString('page=quelora-comments-status', $before['statusUrl']);
        $this->assertSame(202, $queued->get_status());
        $this->assertSame(['queued', ImportStatus::WAITING], [
            $this->body($queued)['result'],
            $this->body($queued)['state'],
        ]);
        $this->assertSame(200, $again->get_status());
        $this->assertSame('already', $this->body($again)['result']);
        $this->assertSame(1, $this->openImports());
    }

    public function test_users_who_are_not_administrators_are_refused(): void
    {
        $this->nativeComments(1);
        $this->logIn('editor');

        $this->assertSame(403, $this->call('GET', '/native-import')->get_status());
        $this->assertSame(403, $this->call('POST', '/native-import')->get_status());
        $this->assertSame(0, $this->openImports());
    }

    public function test_in_cloud_mode_the_import_is_unavailable(): void
    {
        $this->nativeComments(1);
        update_option(OptionNames::MODE, CloudMode::CLOUD);
        $this->logIn('administrator');

        $status = $this->call('GET', '/native-import');
        $start = $this->call('POST', '/native-import');

        $this->assertSame(200, $status->get_status());
        $this->assertFalse($this->body($status)['available']);
        $this->assertSame([409, 'unavailable'], [$start->get_status(), $this->body($start)['code']]);
        $this->assertSame(0, $this->openImports());
    }

    /**
     * Approved native comments by a guest on a new published post.
     */
    private function nativeComments(int $count): void
    {
        $post = self::factory()->post->create(['post_status' => 'publish']);
        self::factory()->comment->create_many($count, [
            'comment_post_ID' => $post,
            'comment_approved' => '1',
            'comment_type' => 'comment',
            'comment_content' => 'A synthetic comment',
            'user_id' => 0,
        ]);
    }

    /**
     * Waiting or running import jobs.
     */
    private function openImports(): int
    {
        $wpdb = $GLOBALS['wpdb'];

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE type = %s AND status IN (%s, %s)',
            $this->jobsTable(),
            NativeImportJob::TYPE,
            JobStatus::PENDING,
            JobStatus::RUNNING
        ));
    }

    private function jobsTable(): string
    {
        return (new TableRegistry($GLOBALS['wpdb']->prefix))->name(TableRegistry::JOBS);
    }
}
