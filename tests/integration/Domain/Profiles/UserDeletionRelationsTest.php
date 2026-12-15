<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Domain\Profiles;

use Quelora\Comments\Domain\Profiles\ProfileHooks;
use Quelora\Comments\Domain\Profiles\ProfileRelationsEraseJob;
use Quelora\Comments\Infrastructure\Cache\WordPressObjectCache;
use Quelora\Comments\Infrastructure\Database\HookGuard;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Jobs\JobRunner;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Integration\Integrations\Privacy\PrivacyTestCase;

/**
 * Decision D107: deleting a WordPress account removes the member's relations (likes, bookmarks, shares, blocks both
 * ways, follows both ways, follow requests, filed report entries, activities) with the other members' counters,
 * a first batch on `deleted_user` and the rest through the `profile-relations-erase` job. The comments stay, under
 * the anonymized profile (decision D87).
 *
 * The callbacks are built as the plugin builds them (Plugin::profileHooks), inside the test's transaction, and
 * replace those of the plugin the suite loaded.
 */
final class UserDeletionRelationsTest extends PrivacyTestCase
{
    private JobRegistry $registry;

    /**
     * Failures the hook guard reported.
     *
     * @var list<string>
     */
    private array $failures = [];

    public function set_up(): void
    {
        parent::set_up();
        $this->registry = new JobRegistry();
        // Jobs queued by earlier activity of the test site are not this test's.
        $this->db()->query($this->db()->prepare('DELETE FROM %i', $this->tables->name(TableRegistry::JOBS)));
        $this->withoutTheLoadedPluginsCallback();
    }

    public function test_deleting_the_account_removes_its_relations_in_the_request(): void
    {
        $this->buildScenario();
        $this->hooks();

        $this->deleteUser($this->memberUser);

        $id = $this->member->id;
        $this->assertSame(0, $this->countRows(TableRegistry::PROFILE_LIKES, 'profile_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::PROFILE_BOOKMARKS, 'profile_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::PROFILE_SHARES, 'profile_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::PROFILE_BLOCKS, 'blocker_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::PROFILE_BLOCKS, 'blocked_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::PROFILE_FOLLOWERS, 'profile_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::PROFILE_FOLLOWERS, 'follower_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::PROFILE_FOLLOW_REQUESTS, 'profile_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::PROFILE_FOLLOW_REQUESTS, 'target_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::REPORT_ENTRIES, 'profile_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::ACTIVITIES, 'profile_id', $id));
        $this->assertSame(0, $this->countRows(TableRegistry::ACTIVITIES, 'target_profile_id', $id));

        // Kept: what other members did, including to the member's comments, and the report about the member.
        $this->assertSame(1, $this->countRows(TableRegistry::PROFILE_LIKES, 'fk_id', $this->mine['top']->id));
        $this->assertSame(1, $this->countRows(TableRegistry::PROFILE_BLOCKS, 'blocker_id', $this->third->id));
        $this->assertSame(1, $this->countRows(TableRegistry::PROFILE_FOLLOWERS, 'follower_id', $this->third->id));
        $this->assertSame(1, $this->countRows(TableRegistry::ACTIVITIES, 'profile_id', $this->third->id));
        $this->assertNotNull($this->reports()->findByTarget($this->mine['top']->id, 'comment'));

        $this->assertSame([], $this->openJobs(), 'A small account is done within the request.');
        $this->assertSame([], $this->failures);
    }

    public function test_the_other_members_counters_follow_the_removed_rows(): void
    {
        $this->buildScenario();
        [$posts, $profiles, $comments] = $this->counted();
        $this->assertSame([2, 1, 1], [
            $this->counter(TableRegistry::PROFILES, 'followersCount', $this->other->id),
            $this->counter(TableRegistry::PROFILES, 'followingCount', $this->other->id),
            $this->counter(TableRegistry::PROFILES, 'blockedCount', $this->other->id),
        ]);
        $this->assertSame(1, $this->counter(TableRegistry::COMMENTS, 'likesCount', $this->theirs['top']->id));
        $shares = $this->counter(TableRegistry::POSTS, 'sharesCount', $this->post1->id);
        $this->hooks();

        $this->deleteUser($this->memberUser);

        $this->assertCountersMatchRecount($posts, $profiles, $comments);
        $this->assertSame([1, 0], [
            $this->counter(TableRegistry::PROFILES, 'followersCount', $this->other->id),
            $this->counter(TableRegistry::PROFILES, 'followingCount', $this->other->id),
        ], 'Olive keeps Theo as a follower and no longer follows the member.');
        $this->assertSame(0, $this->counter(TableRegistry::PROFILES, 'blockedCount', $this->other->id));
        $this->assertSame(0, $this->counter(TableRegistry::COMMENTS, 'likesCount', $this->theirs['top']->id));
        $this->assertSame(1, $this->counter(TableRegistry::COMMENTS, 'likesCount', $this->mine['top']->id));
        $this->assertSame(0, $this->counter(TableRegistry::POSTS, 'likesCount', $this->post1->id));
        $this->assertSame($shares, $this->counter(TableRegistry::POSTS, 'sharesCount', $this->post1->id));
        $this->assertSame(
            [0, 0, 0, 0, 0, 0],
            [
                $this->counter(TableRegistry::PROFILES, 'likesCount', $this->member->id),
                $this->counter(TableRegistry::PROFILES, 'bookmarksCount', $this->member->id),
                $this->counter(TableRegistry::PROFILES, 'sharesCount', $this->member->id),
                $this->counter(TableRegistry::PROFILES, 'blockedCount', $this->member->id),
                $this->counter(TableRegistry::PROFILES, 'followersCount', $this->member->id),
                $this->counter(TableRegistry::PROFILES, 'followingCount', $this->member->id),
            ]
        );
    }

    public function test_comments_keep_their_text_under_the_anonymized_profile(): void
    {
        $this->buildScenario();
        $this->hooks();

        $this->deleteUser($this->memberUser);

        $profile = $this->reload($this->member);
        $this->assertTrue($profile->isDeleted);
        $this->assertNull($profile->email);
        $this->assertNull($profile->wpUserId);
        $this->assertMatchesRegularExpression('/^user(\d{4})?$/D', $profile->name);
        foreach ($this->mine as $key => $comment) {
            $stored = $this->comments()->findById($comment->id);
            $this->assertNotNull($stored, $key);
            $this->assertSame($comment->text, $stored->text, "{$key}: the text stays (decision D87).");
            $this->assertSame($this->member->id, $stored->profileId, $key);
            $this->assertSame($this->member->author, $stored->author, $key);
        }
        $this->assertTrue($this->comments()->findById($this->mine['top']->id)?->visible);
        $this->assertSame('Un commentaire', $this->translations()->find($this->theirs['top']->id, 'fr'));
    }

    public function test_a_large_account_is_finished_by_the_job_in_batches(): void
    {
        $this->buildScenario();
        $job = $this->hooks(2);
        $payload = ProfileRelationsEraseJob::payload($this->member->id);

        $this->deleteUser($this->memberUser);

        $this->assertSame([$payload], $this->openJobs(), 'The rest goes to the queue.');
        $this->assertGreaterThan(0, $this->relationsLeft());

        // A budget already spent: one batch runs, then the job queues its continuation.
        $this->db()->query($this->db()->prepare('DELETE FROM %i', $this->tables->name(TableRegistry::JOBS)));
        $left = $this->relationsLeft();
        $job->handle($payload, Deadline::in($this->clock, 0));
        $this->assertLessThan($left, $this->relationsLeft());
        $this->assertGreaterThan(0, $this->relationsLeft());
        $this->assertSame([$payload], $this->openJobs());

        (new JobRunner(new JobRepository($this->db(), $this->tables), $this->registry, $this->clock))->run();

        $this->assertSame(0, $this->relationsLeft());
        $this->assertSame([], $this->openJobs());
        [$posts, $profiles, $comments] = $this->counted();
        $this->assertCountersMatchRecount($posts, $profiles, $comments);
        $this->assertSame([1, 0], [
            $this->counter(TableRegistry::PROFILES, 'followersCount', $this->other->id),
            $this->counter(TableRegistry::PROFILES, 'followingCount', $this->other->id),
        ]);
        $this->assertSame([], $this->failures);
    }

    public function test_the_job_is_safe_to_run_again_and_for_a_profile_that_is_gone(): void
    {
        $this->buildScenario();
        $job = $this->hooks();
        $this->deleteUser($this->memberUser);
        $after = $this->snapshot();

        $job->handle(ProfileRelationsEraseJob::payload($this->member->id), Deadline::in($this->clock, 60_000));
        $job->handle(ProfileRelationsEraseJob::payload($this->ids->generate()), Deadline::in($this->clock, 60_000));
        $job->handle(['profile' => 'not-an-id'], Deadline::in($this->clock, 60_000));
        $job->handle([], Deadline::in($this->clock, 60_000));

        $this->assertSame($after, $this->snapshot());
        $this->assertSame([], $this->openJobs());
    }

    public function test_the_job_leaves_a_live_members_relations_alone(): void
    {
        $this->buildScenario();
        $job = $this->hooks();
        $before = $this->snapshot();

        $job->handle(ProfileRelationsEraseJob::payload($this->other->id), Deadline::in($this->clock, 60_000));

        $this->assertSame($before, $this->snapshot());
    }

    public function test_on_multisite_removing_a_member_from_the_site_keeps_the_relations(): void
    {
        if (!is_multisite()) {
            $this->markTestSkipped('Multisite only: composer test:integration:multisite.');
        }
        $this->buildScenario();
        $this->hooks();
        $before = $this->snapshot();

        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($this->memberUser);

        $this->assertSame($before, $this->snapshot(), 'The account still exists.');
        $this->assertSame([], $this->openJobs());
    }

    /**
     * Registers the account callbacks as the plugin builds them, with the given batch size; returns the job.
     */
    private function hooks(int $batch = ProfileRelationsEraseJob::BATCH): ProfileRelationsEraseJob
    {
        $queue = new JobQueue(new JobRepository($this->db(), $this->tables), $this->registry, $this->ids, $this->clock);
        $job = Plugin::profileRelationsEraseJob(
            $this->db(),
            $this->tables,
            $this->clock,
            $queue,
            $this->transaction,
            new WordPressObjectCache(),
            $batch
        );
        $this->registry->register(ProfileRelationsEraseJob::TYPE, $job);
        $guard = new HookGuard(
            function (string $message): void {
                $this->failures[] = $message;
            },
            static fn (): bool => is_multisite() && ms_is_switched()
        );
        $hooks = Plugin::profileHooks($this->profiles(), $this->clock, $guard, $job);
        add_action('deleted_user', [$hooks, 'onDeletedUser']);

        return $job;
    }

    /**
     * Unhooks the `deleted_user` callback of the plugin the test suite loaded: its relations job commits its own
     * transactions. WP_UnitTestCase restores the hooks after the test.
     */
    private function withoutTheLoadedPluginsCallback(): void
    {
        global $wp_filter;
        if (!isset($wp_filter['deleted_user'])) {
            return;
        }
        foreach ($wp_filter['deleted_user']->callbacks as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                $function = $callback['function'];
                if (is_array($function) && $function[0] instanceof ProfileHooks) {
                    remove_action('deleted_user', $function, $priority);
                }
            }
        }
    }

    /**
     * Deletes the account the way an administrator does: from the site, or from the network on multisite.
     */
    private function deleteUser(int $userId): void
    {
        if (is_multisite()) {
            require_once ABSPATH . 'wp-admin/includes/ms.php';
            wpmu_delete_user($userId);

            return;
        }
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($userId);
    }

    /**
     * Rows that still tie the member to content or to other members.
     */
    private function relationsLeft(): int
    {
        $id = $this->member->id;
        $count = 0;
        foreach (
            [
                [TableRegistry::PROFILE_LIKES, 'profile_id'],
                [TableRegistry::PROFILE_BOOKMARKS, 'profile_id'],
                [TableRegistry::PROFILE_SHARES, 'profile_id'],
                [TableRegistry::PROFILE_BLOCKS, 'blocker_id'],
                [TableRegistry::PROFILE_BLOCKS, 'blocked_id'],
                [TableRegistry::PROFILE_FOLLOWERS, 'profile_id'],
                [TableRegistry::PROFILE_FOLLOWERS, 'follower_id'],
                [TableRegistry::PROFILE_FOLLOW_REQUESTS, 'profile_id'],
                [TableRegistry::PROFILE_FOLLOW_REQUESTS, 'target_id'],
                [TableRegistry::REPORT_ENTRIES, 'profile_id'],
                [TableRegistry::ACTIVITIES, 'profile_id'],
                [TableRegistry::ACTIVITIES, 'target_profile_id'],
            ] as [$base, $column]
        ) {
            $count += $this->countRows($base, $column, $id);
        }

        return $count;
    }

    /**
     * Payloads of the relations jobs waiting or running, oldest first.
     *
     * @return list<array<mixed>>
     */
    private function openJobs(): array
    {
        $wpdb = $this->db();
        $payloads = $wpdb->get_col($wpdb->prepare(
            'SELECT payload FROM %i WHERE type = %s AND status IN (%s, %s) ORDER BY created_at, _id',
            $this->tables->name(TableRegistry::JOBS),
            ProfileRelationsEraseJob::TYPE,
            JobStatus::PENDING,
            JobStatus::RUNNING
        ));

        return array_map(static fn (string $json): array => (array) json_decode($json, true), $payloads);
    }
}
