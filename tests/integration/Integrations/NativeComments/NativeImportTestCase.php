<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Integrations\NativeComments;

use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Infrastructure\Database\HookGuard;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Imports\CommentImportRepository;
use Quelora\Comments\Infrastructure\Jobs\JobLogQuery;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Jobs\JobRunner;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Jobs\JobSwitches;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Integrations\NativeComments\NativeCommentImporter;
use Quelora\Comments\Integrations\NativeComments\NativeComments;
use Quelora\Comments\Integrations\NativeComments\NativeImport;
use Quelora\Comments\Integrations\NativeComments\NativeImportJob;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Integration\Domain\Posts\PostTestCase;

/**
 * Builds the import of native comments as the plugin does (Plugin::nativeImporter), inside the test's transaction
 * and with the test clock, and native comments to import.
 *
 * The test site's own comments and queued jobs are removed first, so each test sees only the comments it creates.
 */
abstract class NativeImportTestCase extends PostTestCase
{
    /** A guest's name, e-mail and address: what must never reach the Quelora tables. */
    protected const GUEST_NAME = 'Synthetic Guest';
    protected const GUEST_EMAIL = 'synthetic.guest@example.org';
    protected const GUEST_IP = '192.0.2.10';

    protected JobRegistry $registry;

    /**
     * Seconds added to the native comments' dates, so each one is a minute after the previous one.
     */
    private int $minutes = 0;

    public function set_up(): void
    {
        parent::set_up();
        $wpdb = $this->db();
        $wpdb->query($wpdb->prepare('DELETE FROM %i', $wpdb->comments));
        $wpdb->query($wpdb->prepare('DELETE FROM %i', $this->tables->name('quelora_jobs')));
        $this->registry = new JobRegistry();
        $this->registry->register(NativeImportJob::TYPE, new NativeImportJob($this->importer(), $this->queue()));
    }

    protected function importer(): NativeCommentImporter
    {
        return Plugin::nativeImporter(
            $this->db(),
            $this->tables,
            $this->clock,
            $this->ids,
            $this->provisioner(),
            $this->types(),
            $this->transaction
        );
    }

    protected function types(): EnabledPostTypes
    {
        return new EnabledPostTypes(
            new WordPressOptionStore(),
            static function (string $type): bool {
                $object = get_post_type_object($type);

                return null !== $object && $object->public;
            }
        );
    }

    protected function map(): CommentImportRepository
    {
        return new CommentImportRepository($this->db(), $this->tables, $this->clock);
    }

    protected function jobRows(): JobRepository
    {
        return new JobRepository($this->db(), $this->tables);
    }

    protected function queue(): JobQueue
    {
        return new JobQueue($this->jobRows(), $this->registry, $this->ids, $this->clock);
    }

    protected function runner(): JobRunner
    {
        return new JobRunner($this->jobRows(), $this->registry, $this->clock);
    }

    /**
     * The import as its triggers use it.
     */
    protected function import(?NativeCommentImporter $importer = null): NativeImport
    {
        $guard = new HookGuard(static function (string $message): void {
        }, static fn (): bool => false);

        return new NativeImport(
            $importer ?? $this->importer(),
            new NativeComments($this->db(), $this->tables),
            $this->types(),
            $this->queue(),
            new JobScheduler($this->runner(), $this->queue(), $guard, new JobSwitches(new WordPressOptionStore())),
            $this->jobRows(),
            new JobLogQuery($this->db(), $this->tables),
            // As Plugin builds it: only in local mode.
            static fn (): bool => (new CloudMode(new WordPressOptionStore()))->isLocal()
        );
    }

    /**
     * Imports every native comment, in batches of `$batch`; returns the number of batches.
     */
    protected function importAll(int $batch = NativeCommentImporter::BATCH): int
    {
        $importer = $this->importer();
        $after = 0;
        $batches = 0;
        do {
            $result = $importer->batch($after, $batch);
            $after = $result->lastId;
            ++$batches;
        } while ($result->more);

        return $batches;
    }

    /**
     * A native comment by a guest, approved, one minute after the previous one, unless the arguments say otherwise.
     *
     * @param array<string, mixed> $args wp_insert_comment() arguments.
     */
    protected function nativeComment(int $postId, array $args = []): int
    {
        ++$this->minutes;
        $gmt = gmdate('Y-m-d H:i:s', 1577934245 + 60 * $this->minutes); // From 2020-01-02 03:05:05 UTC.

        return (int) self::factory()->comment->create(array_merge([
            'comment_post_ID' => $postId,
            'comment_approved' => '1',
            'comment_type' => 'comment',
            'comment_author' => self::GUEST_NAME,
            'comment_author_email' => self::GUEST_EMAIL,
            'comment_author_url' => 'https://guest.example.org/',
            'comment_author_IP' => self::GUEST_IP,
            'comment_agent' => 'Synthetic Agent/1.0',
            'comment_content' => 'Comment number ' . $this->minutes,
            'comment_date_gmt' => $gmt,
            'comment_date' => get_date_from_gmt($gmt),
            'user_id' => 0,
        ], $args));
    }

    /**
     * A native reply.
     *
     * @param array<string, mixed> $args wp_insert_comment() arguments.
     */
    protected function nativeReply(int $postId, int $parentId, array $args = []): int
    {
        return $this->nativeComment($postId, ['comment_parent' => $parentId] + $args);
    }

    /**
     * The Quelora comment a native comment became, or null.
     */
    protected function imported(int $nativeId): ?CommentRecord
    {
        $handled = $this->map()->find($nativeId);

        return null === $handled || null === $handled->commentId
            ? null
            : $this->comments()->findById($handled->commentId);
    }

    /**
     * The Quelora comment a native comment became; fails when there is none.
     */
    protected function importedOrFail(int $nativeId): CommentRecord
    {
        $comment = $this->imported($nativeId);
        $this->assertNotNull($comment, "native comment {$nativeId} was imported");

        return $comment;
    }

    /**
     * Rows of a plugin table.
     */
    protected function rowCount(string $base): int
    {
        $wpdb = $this->db();

        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $this->tables->name($base)));
    }
}
