<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud;

use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Migration\CloudMigration;
use Quelora\Comments\Domain\Posts\PostReconcileJob;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\SystemClock;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Plugin;

/**
 * The reconcile of the posts trashed or deleted in WordPress while the site was in cloud mode (decision D157,
 * specs/cloud-mode.md §6.1, §6.5): cloud mode does not register the local `trashed_post` and `deleted_post` handlers,
 * so their Quelora posts stay active and linked; the switch back queues `posts-reconcile`, which applies the local
 * rules (D9) to them: the trashed one goes to the trash, the deleted one too and loses its link, an untouched one
 * stays. Running it again changes nothing; it waits while the site is in cloud mode; it walks the posts in batches.
 */
final class PostReconcileTest extends CloudSyncTestCase
{
    public function test_the_way_back_reconciles_the_posts_trashed_or_deleted_in_cloud_mode(): void
    {
        // Three posts published in local mode, each with its Quelora post.
        update_option(OptionNames::MODE, CloudMode::LOCAL);
        self::loadPlugin();
        $trashed = self::factory()->post->create(['post_status' => 'publish']);
        $deleted = self::factory()->post->create(['post_status' => 'publish']);
        $kept = self::factory()->post->create(['post_status' => 'publish']);
        foreach ([$trashed, $deleted, $kept] as $id) {
            $this->assertSame([PostRecord::STATUS_ACTIVE, (string) $id], $this->row($id));
        }

        // In cloud mode one goes to WordPress's trash and another is deleted: the local rows do not follow.
        update_option(OptionNames::MODE, CloudMode::CLOUD);
        self::loadPlugin();
        wp_trash_post($trashed);
        wp_delete_post($deleted, true);
        self::endRequest();
        $this->assertSame([PostRecord::STATUS_ACTIVE, (string) $trashed], $this->row($trashed));
        $this->assertSame([PostRecord::STATUS_ACTIVE, (string) $deleted], $this->row($deleted));

        // The way back, as the Cloud tab sends it, queues the reconcile.
        $this->logIn('administrator');
        $back = $this->call('POST', '/cloud/mode', [
            'mode' => 'local',
            'acknowledge' => [CloudMigration::CLOUD_DATA_NOT_IMPORTED],
        ]);
        $this->assertSame(200, $back->get_status(), (string) wp_json_encode($this->body($back)));
        $this->assertSame(
            [PostReconcileJob::payload()],
            array_column(self::jobsOf(PostReconcileJob::TYPE), 'payload')
        );
        self::loadPlugin();
        self::runQueue();

        $this->assertSame([], self::jobsOf(PostReconcileJob::TYPE));
        $this->assertSame([PostRecord::STATUS_TRASH, (string) $trashed], $this->row($trashed));
        $this->assertSame([PostRecord::STATUS_TRASH, null], $this->row($deleted), 'Trashed and unlinked (D9).');
        $this->assertSame([PostRecord::STATUS_ACTIVE, (string) $kept], $this->row($kept));
        $this->assertSame(
            [null, null],
            [
                $this->column($trashed, 'deletion_movedBy_wp_user_id'),
                $this->column($deleted, 'deletion_movedBy_wp_user_id'),
            ],
            'Who trashed them in WordPress is not known.'
        );
        $this->assertNotNull($this->column($deleted, 'deletion_movedToTrashAt'));

        // A second run changes nothing, through the job or through WP-CLI's reconciler.
        $before = $this->rows([$trashed, $deleted, $kept]);
        global $wpdb;
        $again = Plugin::postReconciler($wpdb)->batch(0, 100);
        $this->assertSame(['last' => $kept, 'checked' => 2, 'trashed' => 0, 'unlinked' => 0, 'more' => false], $again);
        $this->queue()->enqueue(PostReconcileJob::TYPE, PostReconcileJob::payload());
        self::runQueue();
        $this->assertSame($before, $this->rows([$trashed, $deleted, $kept]));

        // Restored in WordPress later, the post follows the local restore rule (D9).
        wp_untrash_post($trashed);
        $this->assertSame([PostRecord::STATUS_ACTIVE, (string) $trashed], $this->row($trashed));
    }

    public function test_a_queued_reconcile_waits_while_the_site_is_in_cloud_mode(): void
    {
        // A post published and trashed in cloud mode: the entity map has its row, still active.
        $postId = self::factory()->post->create(['post_status' => 'publish']);
        wp_trash_post($postId);
        self::endRequest();
        // A reconcile left by an earlier way back, not run before the site went to the cloud again.
        $this->queue()->enqueue(PostReconcileJob::TYPE, PostReconcileJob::payload());

        self::runQueue();

        $this->assertCount(1, self::jobsOf(PostReconcileJob::TYPE), 'The local tables are frozen (D96).');
        $this->assertSame([PostRecord::STATUS_ACTIVE, (string) $postId], $this->row($postId));

        update_option(OptionNames::MODE, CloudMode::LOCAL);
        self::loadPlugin();
        self::runQueue();

        $this->assertSame([], self::jobsOf(PostReconcileJob::TYPE));
        $this->assertSame([PostRecord::STATUS_TRASH, (string) $postId], $this->row($postId));
    }

    public function test_the_job_walks_the_linked_posts_in_batches(): void
    {
        update_option(OptionNames::MODE, CloudMode::LOCAL);
        self::loadPlugin();
        $first = self::factory()->post->create(['post_status' => 'publish']);
        $second = self::factory()->post->create(['post_status' => 'publish']);
        // Both gone without a `deleted_post` the plugin heard, as in cloud mode.
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE ID IN (%d, %d)', $wpdb->posts, $first, $second));
        $queue = $this->queue();
        $job = new PostReconcileJob(Plugin::postReconciler($wpdb), $queue, 1);

        // One batch of one post, then the budget is spent: the job queues its continuation.
        $job->handle(PostReconcileJob::payload(), new Deadline(new SystemClock(), 0));

        $this->assertSame([PostRecord::STATUS_TRASH, null], $this->row($first));
        $this->assertSame([PostRecord::STATUS_ACTIVE, (string) $second], $this->row($second));
        $this->assertSame(
            [PostReconcileJob::payload($first)],
            array_column(self::jobsOf(PostReconcileJob::TYPE), 'payload')
        );

        self::runQueue();

        $this->assertSame([PostRecord::STATUS_TRASH, null], $this->row($second));
        $this->assertSame([], self::jobsOf(PostReconcileJob::TYPE));
    }

    /**
     * The deletion status and `wp_post_id` of a WordPress post's Quelora post.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function row(int $postId): array
    {
        return [$this->column($postId, 'deletion_status'), $this->column($postId, 'wp_post_id')];
    }

    /**
     * Whole rows of WordPress posts' Quelora posts.
     *
     * @param list<int> $postIds
     * @return list<array<string, mixed>|null>
     */
    private function rows(array $postIds): array
    {
        global $wpdb;

        return array_map(
            static fn (int $postId): ?array => $wpdb->get_row($wpdb->prepare(
                'SELECT * FROM %i WHERE entity = %s',
                $wpdb->prefix . 'quelora_posts',
                self::entity($postId)
            ), ARRAY_A),
            $postIds
        );
    }

    private function column(int $postId, string $column): ?string
    {
        global $wpdb;
        $value = $wpdb->get_var($wpdb->prepare(
            'SELECT %i FROM %i WHERE entity = %s',
            $column,
            $wpdb->prefix . 'quelora_posts',
            self::entity($postId)
        ));

        return null === $value ? null : (string) $value;
    }

    /**
     * A queue over the plugin's jobs table that knows the reconcile.
     */
    private function queue(): JobQueue
    {
        global $wpdb;
        $registry = new JobRegistry();
        $queue = new JobQueue(
            new JobRepository($wpdb, new TableRegistry($wpdb->prefix)),
            $registry,
            ObjectIdGenerator::fromSystem(),
            new SystemClock()
        );
        $registry->register(PostReconcileJob::TYPE, new PostReconcileJob(Plugin::postReconciler($wpdb), $queue));

        return $queue;
    }
}
