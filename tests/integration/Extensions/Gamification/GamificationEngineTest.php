<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions\Gamification;

use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\Events\EventMember;
use Quelora\Comments\Extensions\Gamification\Engine\RelevelJob;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Jobs\JobRunner;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\RecordingExtension;

/**
 * The gamification engine of task 7.2 (specs/gamification.md §4) through the real routes: what members earn, that
 * replaying events changes nothing, that removals reverse exactly what was earned (nothing for a capped grant), that
 * liking and unliking past a daily cap never drains the receiver (G3), levels with promotion rows and the relevel
 * job, streaks, the lazy monthly points, and inertness in cloud mode.
 */
final class GamificationEngineTest extends GamificationTestCase
{
    public function test_members_earn_by_the_default_rules(): void
    {
        $comment = $this->postComment($this->user1['token'], 'Hello @fixturetwo');
        $this->postComment($this->user2['token'], 'A reply', $comment);
        $this->toggleLike($this->user2['token'], $comment);
        $this->write('PUT', '/posts/' . $this->post->entity . '/share', $this->user1['token']);

        $this->tick();

        // The comment and its mention share a time: their order is not defined.
        $this->assertEqualsCanonicalizing([
            ['EARN', 'COMMENT_CREATED', 2, 150],
            ['EARN', 'USER_MENTIONED', 0, 20],
            ['EARN', 'LIKE_RECEIVED', 0, 50],
            ['EARN', 'POST_SHARED', 5, 300],
        ], $this->ledger($this->user1['profile']->id));
        $this->assertSame([
            ['EARN', 'REPLY_CREATED', 1, 100],
            ['EARN', 'LIKE_GIVEN', 0, 10],
        ], $this->ledger($this->user2['profile']->id));
        $this->assertSame([7, 520], $this->totals($this->user1['profile']->id));
        $row = $this->profileRow($this->user1['profile']->id) ?? [];
        $this->assertSame('520', (string) $row['monthlyPoints']);
        $this->assertSame($this->levelId('Novice'), $row['currentLevel']);
        $this->assertSame(0, $this->pending());
        $this->assertSame([], $this->reports);
    }

    public function test_replaying_the_same_events_changes_nothing(): void
    {
        $recorded = RecordingExtension::into($this->extensions ?? $this->fail('No extension points.'));
        $comment = $this->postComment($this->user1['token'], 'Hello @fixturetwo');
        $this->toggleLike($this->user2['token'], $comment);
        $this->write('PUT', '/posts/' . $this->post->entity . '/share', $this->user1['token']);
        $this->tick();
        $before = $this->state();

        // The same domain events delivered again, and the tick run again: the same rows, nothing applied twice.
        $recorder = $this->gamification->services()->recorder();
        foreach ($recorded->events as $event) {
            $recorder->record($event);
        }
        $this->tick();
        $this->tick();

        $this->assertCount(3, $recorded->events);
        $this->assertSame($before, $this->state());
        $this->assertSame([7, 520], $this->totals($this->user1['profile']->id));
    }

    public function test_a_post_shared_again_pays_once(): void
    {
        $share = '/posts/' . $this->post->entity . '/share';
        $this->write('PUT', $share, $this->user1['token']);
        $this->write('PUT', $share, $this->user1['token']);
        $this->tick();
        $this->write('PUT', $share, $this->user1['token']);
        $this->tick();

        $this->assertSame([['EARN', 'POST_SHARED', 5, 300]], $this->ledger($this->user1['profile']->id));
        $this->assertSame(3, $this->rowsIn(GamificationTables::EVENTS));
    }

    public function test_deleting_a_comment_reverses_exactly_what_it_earned(): void
    {
        $comment = $this->postComment($this->user1['token'], 'Hello @fixturetwo');
        $this->tick();
        $this->assertSame([2, 170], $this->totals($this->user1['profile']->id));

        $path = '/comments/' . $this->post->entity . '/comment/' . $comment . '/delete';
        $this->assertSame(200, $this->write('DELETE', $path, $this->user1['token'])->get_status());
        $this->tick();

        $this->assertEqualsCanonicalizing([
            ['EARN', 'COMMENT_CREATED', 2, 150],
            ['EARN', 'USER_MENTIONED', 0, 20],
            ['PENALTY', 'COMMENT_CREATED', -2, -150],
            ['PENALTY', 'USER_MENTIONED', 0, -20],
        ], $this->ledger($this->user1['profile']->id));
        $this->assertSame([0, 0], $this->totals($this->user1['profile']->id));
    }

    public function test_hiding_reverses_and_unhiding_pays_again(): void
    {
        $comment = $this->postComment($this->user2['token'], 'A comment');
        $this->tick();

        $this->moderate($comment, 'hide');
        $this->tick();
        $this->assertSame([0, 0], $this->totals($this->user2['profile']->id));

        $this->moderate($comment, 'unhide');
        $this->tick();
        $this->assertSame([2, 150], $this->totals($this->user2['profile']->id));

        $this->moderate($comment, 'hide');
        $this->tick();
        $this->assertSame([0, 0], $this->totals($this->user2['profile']->id));
        $this->assertSame([
            ['EARN', 'COMMENT_CREATED', 2, 150],
            ['PENALTY', 'COMMENT_CREATED', -2, -150],
            ['EARN', 'COMMENT_CREATED', 2, 150],
            ['PENALTY', 'COMMENT_CREATED', -2, -150],
        ], $this->ledger($this->user2['profile']->id));
    }

    public function test_removing_a_capped_comment_reverses_nothing(): void
    {
        $this->setRule('COMMENT_CREATED', ['dailyLimit' => 1]);
        $first = $this->postComment($this->user1['token'], 'First');
        $capped = $this->postComment($this->user1['token'], 'Second');
        $this->tick();
        $this->assertSame([['EARN', 'COMMENT_CREATED', 2, 150]], $this->ledger($this->user1['profile']->id));

        $delete = '/comments/' . $this->post->entity . '/comment/%s/delete';
        $this->write('DELETE', sprintf($delete, $capped), $this->user1['token']);
        $this->tick();
        $this->assertSame([['EARN', 'COMMENT_CREATED', 2, 150]], $this->ledger($this->user1['profile']->id));
        $this->assertSame([2, 150], $this->totals($this->user1['profile']->id));

        $this->moderate($first, 'hide');
        $this->tick();
        $this->assertSame([0, 0], $this->totals($this->user1['profile']->id));
    }

    public function test_liking_and_unliking_past_the_daily_cap_never_drains_the_receiver(): void
    {
        // G3: in the cloud each unlike subtracted the reward, whether the like had paid or not.
        $this->setRule('LIKE_RECEIVED', ['dailyLimit' => 1, 'coinReward' => 3]);
        $paid = $this->postComment($this->user1['token'], 'Paid');
        $other = $this->postComment($this->user1['token'], 'Capped');
        $this->tick();
        $base = $this->totals($this->user1['profile']->id);

        $this->toggleLike($this->user2['token'], $paid);
        $this->tick();
        $this->assertSame([$base[0] + 3, $base[1] + 50], $this->totals($this->user1['profile']->id));
        for ($round = 0; $round < 3; ++$round) {
            $this->toggleLike($this->user2['token'], $other);
            $this->toggleLike($this->user2['token'], $other);
            $this->tick();
            $this->assertSame([$base[0] + 3, $base[1] + 50], $this->totals($this->user1['profile']->id));
        }

        $this->toggleLike($this->user2['token'], $paid);
        $this->tick();
        $this->assertSame($base, $this->totals($this->user1['profile']->id));
        $likes = array_values(array_filter(
            $this->ledger($this->user1['profile']->id),
            static fn (array $row): bool => 'LIKE_RECEIVED' === $row[1]
        ));
        $this->assertSame([['EARN', 'LIKE_RECEIVED', 3, 50], ['PENALTY', 'LIKE_RECEIVED', -3, -50]], $likes);
    }

    public function test_a_promotion_writes_a_level_up_row_and_a_demotion_none(): void
    {
        $this->setLevelPoints('Seed', 100);
        $comment = $this->postComment($this->user1['token'], 'Enough for Seed');
        $this->tick();

        $row = $this->profileRow($this->user1['profile']->id) ?? [];
        $this->assertSame($this->levelId('Seed'), $row['currentLevel']);
        $this->assertSame(
            [['EARN', 'COMMENT_CREATED', 2, 150], ['LEVEL_UP_REWARD', 'SYSTEM', 0, 0]],
            $this->ledger($this->user1['profile']->id)
        );
        $this->assertSame('Level Up: Seed', $this->lastDescription($this->user1['profile']->id));

        $this->moderate($comment, 'hide');
        $this->tick();

        $row = $this->profileRow($this->user1['profile']->id) ?? [];
        $this->assertSame($this->levelId('Novice'), $row['currentLevel']);
        $this->assertCount(3, $this->ledger($this->user1['profile']->id), 'The demotion writes no row.');
    }

    public function test_the_relevel_job_follows_level_changes_without_ledger_rows(): void
    {
        $this->postComment($this->user1['token'], 'One comment');
        $this->tick();
        $profile = $this->user1['profile']->id;
        $this->assertSame($this->levelId('Novice'), ($this->profileRow($profile) ?? [])['currentLevel']);

        $this->setLevelPoints('Seed', 100);
        $this->gamification->services()->relevel()?->queue();
        $this->runQueue();
        $this->assertSame($this->levelId('Seed'), ($this->profileRow($profile) ?? [])['currentLevel']);

        $this->db()->delete($this->gamificationTables->name(GamificationTables::LEVELS), ['name' => 'Seed']);
        $this->gamification->services()->relevel()?->queue();
        $this->runQueue();
        $this->assertSame($this->levelId('Novice'), ($this->profileRow($profile) ?? [])['currentLevel']);
        $this->assertSame([['EARN', 'COMMENT_CREATED', 2, 150]], $this->ledger($profile));
    }

    public function test_a_relevel_run_starts_over_when_the_levels_changed_while_it_ran(): void
    {
        $relevel = $this->gamification->services()->relevel() ?? $this->fail('No relevel job.');
        $relevel->queue();
        $relevel->queue();
        $this->assertSame(1, $this->relevelRuns(), 'One run waits at a time.');
        $this->runQueue();
        $this->assertSame(0, $this->relevelRuns(), 'A run that saw the levels as they are queues nothing.');

        // A continuation carries the levels its run started with; they changed since.
        $relevel->handle(['levels' => 'levels before the change'], Deadline::in($this->clock, 20_000));
        $this->assertSame(1, $this->relevelRuns(), 'The run starts over from the first profile.');
    }

    public function test_the_streak_counts_own_activity_days_and_a_freeze_bridges_a_gap(): void
    {
        $profile = $this->user1['profile']->id;
        $comment = $this->postComment($this->user1['token'], 'Day one');
        $this->tick();
        $this->assertSame([1, 1], $this->streak($profile));

        $this->clock->advance(86_400_000);
        $this->toggleLike($this->user1['token'], $this->vars['COMMENT_ID_2']);
        $this->tick();
        $this->assertSame([2, 2], $this->streak($profile));

        // A like received is not an activity of one's own.
        $this->clock->advance(86_400_000);
        $this->toggleLike($this->user2['token'], $comment);
        $this->tick();
        $this->assertSame([2, 2], $this->streak($profile));

        $this->db()->update(
            $this->gamificationTables->name(GamificationTables::PROFILES),
            ['streaks_freezeInventory' => 1],
            ['profile_id' => $profile]
        );
        $this->clock->advance(86_400_000);
        $this->postComment($this->user1['token'], 'After a gap');
        $this->tick();
        $this->assertSame([3, 3], $this->streak($profile));
        $this->assertContains(['SPEND', 'SYSTEM', 0, 0], $this->ledger($profile));

        $this->clock->advance(3 * 86_400_000);
        $this->postComment($this->user1['token'], 'After another gap');
        $this->tick();
        $this->assertSame([1, 3], $this->streak($profile));
    }

    public function test_monthly_points_restart_in_a_new_month_and_keep_last_months_reversals_out(): void
    {
        $profile = $this->user1['profile']->id;
        $old = $this->postComment($this->user1['token'], 'Last month');
        $this->tick();
        $firstPeriod = (string) ($this->profileRow($profile) ?? [])['monthly_period'];

        $this->clock->advance(32 * 86_400_000);
        $this->postComment($this->user1['token'], 'This month');
        $this->tick();
        $row = $this->profileRow($profile) ?? [];
        $this->assertNotSame($firstPeriod, $row['monthly_period']);
        $this->assertSame(['150', '300'], [(string) $row['monthlyPoints'], (string) $row['lifetimePoints']]);

        $this->moderate($old, 'hide');
        $this->tick();
        $row = $this->profileRow($profile) ?? [];
        $this->assertSame(['150', '150'], [(string) $row['monthlyPoints'], (string) $row['lifetimePoints']]);
    }

    public function test_a_banned_member_earns_nothing_more_but_loses_what_a_hidden_comment_earned(): void
    {
        $comment = $this->postComment($this->user2['token'], 'Before the ban');
        $this->tick();
        $this->db()->update(
            $this->db()->prefix . TableRegistry::PROFILES,
            ['isBanned' => 1],
            ['_id' => $this->user2['profile']->id]
        );

        $this->moderate($comment, 'hide');
        $this->tick();

        $this->assertSame([0, 0], $this->totals($this->user2['profile']->id));
    }

    public function test_a_revoke_whose_grant_was_pruned_reverses_the_ledger_row(): void
    {
        $comment = $this->postComment($this->user2['token'], 'Pruned grant');
        $this->tick();
        $db = $this->db();
        $db->query($db->prepare('DELETE FROM %i', $this->gamificationTables->name(GamificationTables::EVENTS)));

        $this->moderate($comment, 'hide');
        $this->tick();

        $this->assertSame([0, 0], $this->totals($this->user2['profile']->id));
        $this->moderate($comment, 'unhide');
        $this->moderate($comment, 'hide');
        $this->tick();
        $this->assertSame([0, 0], $this->totals($this->user2['profile']->id));
        $this->assertCount(4, $this->ledger($this->user2['profile']->id));
    }

    public function test_in_cloud_mode_nothing_is_recorded_or_applied(): void
    {
        $this->postComment($this->user1['token'], 'Recorded in local mode');
        $tick = $this->gamification->services()->tick();
        $this->assertTrue($tick->due());
        update_option(OptionNames::MODE, 'cloud');

        // The core does not write comments locally in cloud mode; an event delivered anyway is not recorded.
        $this->gamification->services()->recorder()->record(new DomainEvent(
            str_repeat('a', 24),
            DomainEvent::POST_SHARED,
            SqlDateTime::fromMilliseconds($this->clock->now),
            new EventMember($this->user2['profile']->id, false, $this->user2['userId']),
            null,
            $this->post->id
        ));
        $this->tick();

        $this->assertFalse($tick->due());
        $this->assertSame(1, $this->pending());
        $this->assertSame(0, $this->rowsIn(GamificationTables::LEDGERS));

        update_option(OptionNames::MODE, 'local');
        $this->tick();
        $this->assertSame(0, $this->pending());
        $this->assertSame([2, 150], $this->totals($this->user1['profile']->id));
    }

    /**
     * Every row the engine writes, for before/after comparisons.
     *
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $db = $this->db();
        $state = [];
        foreach ([GamificationTables::EVENTS, GamificationTables::LEDGERS, GamificationTables::PROFILES] as $base) {
            $state[$base] = $db->get_results(
                $db->prepare('SELECT * FROM %i ORDER BY _id', $this->gamificationTables->name($base)),
                ARRAY_A
            );
        }

        return $state;
    }

    private function pending(): int
    {
        $db = $this->db();

        return (int) $db->get_var($db->prepare(
            'SELECT COUNT(*) FROM %i WHERE processed_at IS NULL',
            $this->gamificationTables->name(GamificationTables::EVENTS)
        ));
    }

    /**
     * [current, longest] of a member's streak.
     *
     * @return array{int, int}
     */
    private function streak(string $profileId): array
    {
        $row = $this->profileRow($profileId) ?? [];

        return [(int) $row['streaks_current'], (int) $row['streaks_longest']];
    }

    private function setLevelPoints(string $name, int $points): void
    {
        $this->db()->update(
            $this->gamificationTables->name(GamificationTables::LEVELS),
            ['minPoints' => $points],
            ['name' => $name]
        );
    }

    private function lastDescription(string $profileId): string
    {
        $db = $this->db();

        return (string) $db->get_var($db->prepare(
            'SELECT description FROM %i WHERE profile_id = %s ORDER BY _id DESC LIMIT 1',
            $this->gamificationTables->name(GamificationTables::LEDGERS),
            $profileId
        ));
    }

    /**
     * Waiting `gamification-relevel` runs.
     */
    private function relevelRuns(): int
    {
        $db = $this->db();

        return (int) $db->get_var($db->prepare(
            'SELECT COUNT(*) FROM %i WHERE type = %s AND status = %s',
            $db->prefix . TableRegistry::JOBS,
            RelevelJob::TYPE,
            JobStatus::PENDING
        ));
    }

    /**
     * Runs the queued jobs, as the cron runner would.
     */
    private function runQueue(): void
    {
        $db = $this->db();
        (new JobRunner(new JobRepository($db, new TableRegistry($db->prefix)), $this->jobTypes, $this->clock))->run();
    }
}
