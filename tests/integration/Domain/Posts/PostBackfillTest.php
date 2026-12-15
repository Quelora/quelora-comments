<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Domain\Posts;

use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Domain\Posts\PostBackfillJob;
use Quelora\Comments\Domain\Posts\PublishedPostIds;
use Quelora\Comments\Domain\Posts\WordPressPosts;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Jobs\JobRunner;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Plugin;

/**
 * Covers the posts backfill of decision D73: the job that creates the rows of posts published before the plugin
 * ran, in batches that resume across runs, and the moments it is queued.
 */
final class PostBackfillTest extends PostTestCase
{
    private JobRegistry $registry;

    public function set_up(): void
    {
        parent::set_up();
        $this->registry = new JobRegistry();
        // Jobs queued by earlier activity of the test site (activation, option changes) are not this test's.
        $this->db()->query($this->db()->prepare('DELETE FROM %i', $this->tables->name('quelora_jobs')));
    }

    public function tear_down(): void
    {
        unregister_post_type('quelora_product');
        parent::tear_down();
    }

    public function test_the_backfill_covers_existing_posts_in_several_batches(): void
    {
        $ids = $this->postsWithoutRows(5);
        $job = $this->job(2);

        $job->handle(PostBackfillJob::payload(), Deadline::in($this->clock, 60_000));

        foreach ($ids as $id) {
            $this->assertTrue($this->hasRow($id), "post {$id}");
        }
        $this->assertSame([], $this->openBackfills(), 'Finished within the budget: no continuation.');
    }

    public function test_a_backfill_out_of_time_continues_where_it_stopped(): void
    {
        $ids = $this->postsWithoutRows(5);
        $job = $this->job(2);
        $this->registry->register(PostBackfillJob::TYPE, $job);

        // A budget already spent: the first batch runs, then the job hands over. The walk starts at these posts, so
        // the site's own sample content does not take the first batch.
        $job->handle(PostBackfillJob::payload($ids[0] - 1), Deadline::in($this->clock, 0));

        $this->assertSame([true, true, false, false, false], $this->rows($ids));
        $this->assertSame([['after' => $ids[1]]], $this->openBackfills());

        (new JobRunner(new JobRepository($this->db(), $this->tables), $this->registry, $this->clock))->run();

        $this->assertSame([true, true, true, true, true], $this->rows($ids));
        $this->assertSame([], $this->openBackfills());
    }

    public function test_running_the_backfill_again_changes_nothing(): void
    {
        $ids = $this->postsWithoutRows(3);
        $job = $this->job(2);
        $job->handle(PostBackfillJob::payload(), Deadline::in($this->clock, 60_000));
        $first = $this->posts()->findByWpPostId($ids[0]);
        $this->clock->advance(5000);

        $job->handle(PostBackfillJob::payload(), Deadline::in($this->clock, 60_000));

        $this->assertEquals($first, $this->posts()->findByWpPostId($ids[0]), 'Existing rows are left as they are.');
        foreach ($ids as $id) {
            $this->assertTrue($this->hasRow($id));
        }
    }

    public function test_the_backfill_skips_drafts_and_disabled_types(): void
    {
        register_post_type('quelora_product', ['public' => true]);
        $draft = $this->wpPost(['post_status' => 'draft']);
        $private = $this->wpPost(['post_status' => 'private']);
        $product = $this->wpPost(['post_type' => 'quelora_product']);
        $page = $this->withoutRow($this->wpPost(['post_type' => 'page']));
        update_option(OptionNames::POST_TYPES, ['post']);

        $this->job(10)->handle(PostBackfillJob::payload(), Deadline::in($this->clock, 60_000));

        foreach ([$draft, $private, $product, $page] as $id) {
            $this->assertFalse($this->hasRow($id), get_post_status($id) . ' ' . get_post_type($id));
        }
    }

    public function test_activation_queues_one_backfill(): void
    {
        global $wpdb;
        $plugin = Plugin::create(QUELORA_COMMENTS_FILE, $wpdb);

        $plugin->activate();
        $plugin->activate();

        $this->assertSame([['after' => 0]], $this->openBackfills());
        $plugin->deactivate();
    }

    public function test_a_new_plugin_version_queues_one_backfill(): void
    {
        global $wpdb;
        delete_option(OptionNames::PLUGIN_VERSION);
        $plugin = Plugin::create(QUELORA_COMMENTS_FILE, $wpdb);

        $plugin->migrateIfNeeded();
        $this->assertSame([['after' => 0]], $this->openBackfills());
        $this->assertSame(QUELORA_COMMENTS_VERSION, get_option(OptionNames::PLUGIN_VERSION));

        $this->db()->query($this->db()->prepare('DELETE FROM %i', $this->tables->name('quelora_jobs')));
        $plugin->migrateIfNeeded();
        $this->assertSame([], $this->openBackfills(), 'Once per version.');
    }

    public function test_enabling_a_post_type_queues_a_backfill_and_disabling_one_does_not(): void
    {
        register_post_type('quelora_product', ['public' => true]);

        update_option(OptionNames::POST_TYPES, ['post']);
        $this->assertSame([], $this->openBackfills(), 'Pages were disabled: nothing to create.');

        update_option(OptionNames::POST_TYPES, ['post', 'quelora_product']);
        $this->assertSame([['after' => 0]], $this->openBackfills());
    }

    public function test_choosing_post_types_for_the_first_time_queues_a_backfill_when_one_is_new(): void
    {
        register_post_type('quelora_product', ['public' => true]);
        delete_option(OptionNames::POST_TYPES);

        add_option(OptionNames::POST_TYPES, ['post', 'page', 'quelora_product']);

        $this->assertSame([['after' => 0]], $this->openBackfills());
    }

    /**
     * Published posts whose Quelora post is missing, as on a site where the plugin was just installed.
     *
     * @return list<int>
     */
    private function postsWithoutRows(int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $ids[] = $this->withoutRow($this->wpPost());
        }

        return $ids;
    }

    /**
     * Whether each post has its Quelora post.
     *
     * @param list<int> $ids
     * @return list<bool>
     */
    private function rows(array $ids): array
    {
        return array_map(fn (int $id): bool => $this->hasRow($id), $ids);
    }

    private function job(int $batch): PostBackfillJob
    {
        $types = new EnabledPostTypes(
            new WordPressOptionStore(),
            static fn (string $type): bool => (bool) get_post_type_object($type)?->public
        );

        return new PostBackfillJob(
            new PublishedPostIds($this->db()),
            new WordPressPosts(),
            $this->posts(),
            $this->provisioner(),
            $types,
            new JobQueue(new JobRepository($this->db(), $this->tables), $this->registry, $this->ids, $this->clock),
            $batch
        );
    }

    /**
     * Payloads of the backfill jobs waiting or running, oldest first.
     *
     * @return list<array<mixed>>
     */
    private function openBackfills(): array
    {
        $wpdb = $this->db();
        $payloads = $wpdb->get_col($wpdb->prepare(
            'SELECT payload FROM %i WHERE type = %s AND status IN (%s, %s) ORDER BY created_at, _id',
            $this->tables->name('quelora_jobs'),
            PostBackfillJob::TYPE,
            JobStatus::PENDING,
            JobStatus::RUNNING
        ));

        return array_map(static fn (string $json): array => (array) json_decode($json, true), $payloads);
    }
}
