<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions\Gamification;

use Quelora\Comments\Extensions\Gamification\Claims\ClaimRefused;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\RecordingExtension;
use WP_REST_Response;

/**
 * Quests and claims of task 7.3 (specs/gamification.md §4.7, §4.8, §5.4) through the real routes: a daily quest
 * completes, is claimed once and resets the next site day; a claim that loses the race to another one of the same
 * member is refused; a daily streak reward can be claimed (G1); INFINITE quests repeat; reversals take counts back;
 * every refusal answers the cloud's text; the route exists only while gamification is on and the site is local.
 *
 * Each test starts at noon (UTC, the site's timezone here), so the writes of a test never cross a midnight by chance.
 */
final class GamificationClaimsTest extends GamificationTestCase
{
    private const DAY = 86_400_000;

    public function set_up(): void
    {
        parent::set_up();
        $this->clock->now = (intdiv($this->clock->now, self::DAY) + 1) * self::DAY + self::DAY / 2;
    }

    public function test_a_daily_quest_completes_is_claimed_once_and_resets_next_day(): void
    {
        $quest = $this->addQuest();
        $profile = $this->user1['profile']->id;
        $today = gmdate('Y-m-d', intdiv($this->clock->now, 1000));
        $this->postComment($this->user1['token'], 'First of the day');
        $this->tick();
        $this->assertRefused(ClaimRefused::NOT_COMPLETED, $this->claim($this->user1['token'], $this->quest($quest)));
        $this->postComment($this->user1['token'], 'Second of the day');
        $this->tick();
        $this->assertSame([[$today, 2, 0]], $this->progressOf($profile, $quest));
        [$coins, $xp] = $this->totals($profile);

        $claimed = $this->claim($this->user1['token'], $this->quest($quest));

        $this->assertSame(200, $claimed->get_status(), (string) wp_json_encode($claimed->get_data()));
        $body = $this->body($claimed);
        $this->assertSame([true, 10, 30], [$body['success'], $body['rewardAmount'], $body['rewardXp']]);
        $this->assertSame([$coins + 10, $xp + 30], $this->totals($profile));
        $this->assertSame($coins + 10, $body['newState']['walletBalance']);
        $this->assertSame(
            [['id' => $quest, 'title' => 'Comment twice', 'icon' => 'star', 'target' => 2, 'progress' => 2,
                'reward' => 10, 'rewardCoins' => 10, 'rewardXp' => 30, 'status' => 'completed']],
            $body['newState']['dailyQuests']
        );
        $this->assertSame('private, no-store', $claimed->get_headers()['Cache-Control'] ?? null);
        $this->assertSame([[$today, 2, 1]], $this->progressOf($profile, $quest));
        $this->assertContains(['QUEST_REWARD', 'USER_ACTION', 10, 30], $this->ledger($profile));

        // Once per period: claiming again, or counting more, pays nothing more.
        $this->assertRefused(ClaimRefused::QUEST_CLAIMED, $this->claim($this->user1['token'], $this->quest($quest)));
        $this->postComment($this->user1['token'], 'Third of the day');
        $this->tick();
        $this->assertRefused(ClaimRefused::QUEST_CLAIMED, $this->claim($this->user1['token'], $this->quest($quest)));
        $this->assertSame(1, $this->rewards($profile, 'QUEST_REWARD'));

        // The next site day is a new period.
        $this->clock->advance(self::DAY);
        $tomorrow = gmdate('Y-m-d', intdiv($this->clock->now, 1000));
        $this->assertRefused(ClaimRefused::NO_PROGRESS, $this->claim($this->user1['token'], $this->quest($quest)));
        $this->postComment($this->user1['token'], 'First of the next day');
        $this->postComment($this->user1['token'], 'Second of the next day');
        $this->tick();
        $this->assertSame([[$today, 3, 1], [$tomorrow, 2, 0]], $this->progressOf($profile, $quest));
        $this->assertSame(200, $this->claim($this->user1['token'], $this->quest($quest))->get_status());
        $this->assertSame(2, $this->rewards($profile, 'QUEST_REWARD'));
    }

    public function test_a_claim_decides_under_the_members_lock_so_one_that_waited_is_refused(): void
    {
        $quest = $this->addQuest(['criteria_targetCount' => 1]);
        $profile = $this->user1['profile']->id;
        $this->postComment($this->user1['token'], 'Completes the quest');
        $this->tick();
        $this->postComment($this->user1['token'], 'Makes the streak claimable');
        $this->tick();
        $profiles = $this->gamificationTables->name(GamificationTables::PROFILES);
        $progress = $this->gamificationTables->name(GamificationTables::QUEST_PROGRESSES);
        $today = gmdate('Y-m-d', intdiv($this->clock->now, 1000));

        // A competing claim of the same member commits while this one waits for the member's lock: on a real
        // server the lock makes it wait (tests/e2e/gamification.spec.mjs sends concurrent claims); on the test's one
        // connection the winner's commit is written at the moment this claim takes the lock. What it reads after the
        // lock decides, so it refuses and pays nothing.
        $queries = [];
        $competitor = function (string $query) use ($profiles, $progress, $profile, $quest, $today, &$queries): string {
            $mine = str_contains($query, $profiles) || str_contains($query, $progress);
            if ($mine) {
                $queries[] = $query;
            }
            if ($mine && 1 === count($queries)) {
                $db = $this->db();
                $db->query($db->prepare(
                    'UPDATE %i SET isClaimed = 1, status = %s WHERE profile_id = %s AND quest_id = %s',
                    $progress,
                    'COMPLETED',
                    $profile,
                    $quest
                ));
                $db->query($db->prepare(
                    'UPDATE %i SET streaks_lastClaimDate = %s WHERE profile_id = %s',
                    $profiles,
                    $today,
                    $profile
                ));
            }

            return $query;
        };
        $before = $this->totals($profile);
        $answers = [];
        foreach ([$this->quest($quest), ['type' => 'streak']] as $body) {
            $this->clock->advance(3000);
            $this->newRequest();
            $queries = [];
            add_filter('query', $competitor);
            try {
                $answers[] = $this->dispatch(
                    'POST',
                    '/gamification/claim',
                    ['Authorization' => 'Bearer ' . $this->user1['token']],
                    $body
                );
            } finally {
                remove_filter('query', $competitor);
            }
            // The member's row is the first thing a claim touches, and it locks it.
            $this->assertStringContainsString($profiles, $queries[0]);
            $this->assertStringEndsWith('FOR UPDATE', $queries[0]);
        }

        $this->assertRefused(ClaimRefused::QUEST_CLAIMED, $answers[0]);
        $this->assertRefused(ClaimRefused::STREAK_CLAIMED, $answers[1]);
        $this->assertSame($before, $this->totals($profile));
        $this->assertSame(0, $this->rewards($profile, 'QUEST_REWARD'));
        $this->assertSame(0, $this->rewards($profile, 'STREAK_BONUS'));
    }

    public function test_a_daily_streak_reward_can_be_claimed(): void
    {
        $profile = $this->user1['profile']->id;
        $this->postComment($this->user1['token'], 'Day one');
        $this->tick();
        [$coins, $xp] = $this->totals($profile);
        $this->assertTrue($this->state()['streakClaimable']);

        $claimed = $this->claim($this->user1['token'], ['type' => 'streak']);

        // The default STREAK_BONUS rule pays 50 coins and 2,500 XP; the cloud never paid a daily claim (G1).
        $this->assertSame(200, $claimed->get_status(), (string) wp_json_encode($claimed->get_data()));
        $body = $this->body($claimed);
        $this->assertSame([true, 50, 2500], [$body['success'], $body['rewardAmount'], $body['rewardXp']]);
        $this->assertSame([1, false], [$body['newState']['streak'], $body['newState']['streakClaimable']]);
        $this->assertSame([$coins + 50, $xp + 2500], $this->totals($profile));
        $row = $this->profileRow($profile) ?? [];
        $this->assertSame(gmdate('Y-m-d', intdiv($this->clock->now, 1000)), $row['streaks_lastClaimDate']);
        $this->assertSame(1, $this->rewards($profile, 'STREAK_BONUS'));
        $this->assertRefused(ClaimRefused::STREAK_CLAIMED, $this->claim($this->user1['token'], ['type' => 'streak']));

        // The next day, before any activity: yesterday's activity was claimed already.
        $this->clock->advance(self::DAY);
        $this->assertRefused(ClaimRefused::NO_STREAK, $this->claim($this->user1['token'], ['type' => 'streak']));
        $this->toggleLike($this->user1['token'], $this->vars['COMMENT_ID_2']);
        $this->tick();
        $claimed = $this->claim($this->user1['token'], ['type' => 'streak']);
        $this->assertSame(200, $claimed->get_status());
        $this->assertSame(2, $this->body($claimed)['newState']['streak']);

        // Acted yesterday, not claimed since: claimable today without acting today.
        $this->clock->advance(self::DAY);
        $this->postComment($this->user1['token'], 'Day three');
        $this->tick();
        $this->clock->advance(self::DAY);
        $this->assertSame(200, $this->claim($this->user1['token'], ['type' => 'streak'])->get_status());
        $this->assertSame(3, $this->rewards($profile, 'STREAK_BONUS'));
    }

    public function test_a_weekly_streak_pays_more_and_starts_a_new_cycle(): void
    {
        $profile = $this->user1['profile']->id;
        $this->postComment($this->user1['token'], 'Activity');
        $this->tick();
        $this->setProfile($profile, ['streaks_current' => 7]);

        $claimed = $this->claim($this->user1['token'], ['type' => 'streak']);

        $this->assertSame(200, $claimed->get_status());
        $this->assertSame([250, 5000], [$this->body($claimed)['rewardAmount'], $this->body($claimed)['rewardXp']]);
        $this->assertSame(0, $this->body($claimed)['newState']['streak']);
        $this->assertSame('Weekly Streak Claim: Cycle Reset', $this->lastDescription($profile));
    }

    public function test_an_inactive_streak_rule_closes_streak_claims(): void
    {
        $this->postComment($this->user1['token'], 'Activity');
        $this->tick();
        $this->setRule('STREAK_BONUS', ['active' => 0]);

        $this->assertFalse($this->state()['streakClaimable']);
        $this->assertRefused(
            ClaimRefused::STREAK_DISABLED,
            $this->claim($this->user1['token'], ['type' => 'streak'])
        );
    }

    public function test_refusals_answer_the_clouds_texts(): void
    {
        $token = $this->user1['token'];
        // No gamification profile yet: nothing to claim.
        $this->assertRefused(ClaimRefused::NO_PROFILE, $this->claim($token, ['type' => 'streak']));
        $this->postComment($token, 'Makes a profile');
        $this->tick();

        $this->assertRefused(ClaimRefused::INVALID_TYPE, $this->claim($token, ['type' => 'badge']));
        $this->assertRefused(ClaimRefused::INVALID_TYPE, $this->claim($token, []));
        $this->assertRefused(ClaimRefused::NO_QUEST, $this->claim($token, $this->quest('not-an-id')));
        $this->assertRefused(ClaimRefused::NO_QUEST, $this->claim($token, $this->quest(str_repeat('a', 24))));
        $inactive = $this->addQuest(['active' => 0, 'criteria_targetCount' => 1]);
        $this->assertRefused(ClaimRefused::NO_QUEST, $this->claim($token, $this->quest($inactive)));
        $ended = $this->addQuest([
            'criteria_targetCount' => 1,
            'endDate' => SqlDateTime::fromMilliseconds($this->clock->now - 1000),
        ]);
        $this->assertRefused(ClaimRefused::NO_QUEST, $this->claim($token, $this->quest($ended)));
        $quest = $this->addQuest(['criteria_targetCount' => 1]);
        $this->assertRefused(ClaimRefused::NO_PROGRESS, $this->claim($token, $this->quest($quest)));

        // The quest's current target decides, not the one copied when the row was counted (G12).
        $this->postComment($token, 'Counts for the quest');
        $this->tick();
        $this->db()->update(
            $this->gamificationTables->name(GamificationTables::QUESTS),
            ['criteria_targetCount' => 2],
            ['_id' => $quest]
        );
        $this->assertSame('active', $this->questIn($this->state(), $quest)['status']);
        $this->assertRefused(ClaimRefused::NOT_COMPLETED, $this->claim($token, $this->quest($quest)));
        $this->assertSame(0, $this->rewards($this->user1['profile']->id, 'QUEST_REWARD'));
    }

    public function test_the_claim_needs_a_session(): void
    {
        $this->clock->advance(3000);
        $this->newRequest();
        $answer = $this->dispatch('POST', '/gamification/claim', [], ['type' => 'streak']);

        $this->assertSame(401, $answer->get_status());
        $this->assertSame(['message' => 'Authorization token missing or malformed.'], $answer->get_data());
    }

    public function test_a_quest_counts_only_its_action_within_its_dates_paid_or_not(): void
    {
        $profile = $this->user1['profile']->id;
        $bookmarks = $this->addQuest(['criteria_actionType' => 'POST_BOOKMARKED', 'frequency' => 'WEEKLY']);
        $later = $this->addQuest(['startDate' => SqlDateTime::fromMilliseconds($this->clock->now + self::DAY)]);
        $comments = $this->addQuest(['frequency' => 'ONETIME', 'criteria_targetCount' => 3]);
        $this->setRule('COMMENT_CREATED', ['dailyLimit' => 1]);

        $this->write('POST', '/profile/' . $this->post->entity . '/bookmark', $this->user1['token']);
        $this->postComment($this->user1['token'], 'Paid');
        $this->postComment($this->user1['token'], 'Capped, still counted');
        $this->tick();

        // A bookmark earns no rule (no reward) and counts; a capped comment counts; a quest not started yet does not.
        $seconds = intdiv($this->clock->now, 1000);
        $week = gmdate('o', $seconds) . '-W' . (int) gmdate('W', $seconds);
        $this->assertSame([[$week, 1, 0]], $this->progressOf($profile, $bookmarks));
        $this->assertSame([['LIFETIME', 2, 0]], $this->progressOf($profile, $comments));
        $this->assertSame([], $this->progressOf($profile, $later));
        $outcomes = $this->outcomes($profile);
        $this->assertContains([['quest_id' => $bookmarks, 'periodId' => $week]], array_column($outcomes, 'quests'));
        $this->assertContains('daily cap', array_column($outcomes, 'skipped'));
    }

    public function test_a_removal_takes_its_count_back_and_replaying_changes_nothing(): void
    {
        $recorded = RecordingExtension::into($this->extensions ?? $this->fail('No extension points.'));
        $profile = $this->user1['profile']->id;
        $quest = $this->addQuest();
        $kept = $this->postComment($this->user1['token'], 'Kept');
        $removed = $this->postComment($this->user1['token'], 'Removed');
        $this->tick();
        $this->assertSame(2, $this->progressOf($profile, $quest)[0][1]);

        $this->moderate($removed, 'hide');
        $this->tick();
        $this->assertSame(1, $this->progressOf($profile, $quest)[0][1]);

        // The same domain events delivered again: nothing counted twice, nothing taken back twice.
        $recorder = $this->gamification->services()->recorder();
        foreach ($recorded->events as $event) {
            $recorder->record($event);
        }
        $this->tick();
        $this->tick();
        $this->assertSame(1, $this->progressOf($profile, $quest)[0][1]);
        $this->assertNotSame('', $kept);
    }

    public function test_a_claimed_period_keeps_its_count_when_a_removal_follows(): void
    {
        $profile = $this->user1['profile']->id;
        $quest = $this->addQuest(['criteria_targetCount' => 1]);
        $comment = $this->postComment($this->user1['token'], 'Completes the quest');
        $this->tick();
        $this->assertSame(200, $this->claim($this->user1['token'], $this->quest($quest))->get_status());

        $this->moderate($comment, 'hide');
        $this->tick();

        $today = gmdate('Y-m-d', intdiv($this->clock->now, 1000));
        $this->assertSame([[$today, 1, 1]], $this->progressOf($profile, $quest));
    }

    public function test_an_infinite_quest_repeats_and_a_removal_after_its_claim_is_owed(): void
    {
        $profile = $this->user1['profile']->id;
        $quest = $this->addQuest(['frequency' => 'INFINITE', 'criteria_targetCount' => 1]);
        $first = $this->postComment($this->user1['token'], 'First');
        $this->tick();
        $this->assertSame(200, $this->claim($this->user1['token'], $this->quest($quest))->get_status());
        $this->assertSame([['LIFETIME', 0, 0]], $this->progressOf($profile, $quest));

        // Removing what a claim already used leaves a debt: posting again pays it back instead of completing the
        // quest again, so posting and removing cannot farm an INFINITE quest.
        $this->moderate($first, 'hide');
        $this->tick();
        $this->assertSame([['LIFETIME', -1, 0]], $this->progressOf($profile, $quest));
        $this->assertSame(['progress' => 0, 'status' => 'active'], array_intersect_key(
            $this->questIn($this->state(), $quest),
            ['progress' => 0, 'status' => '']
        ));
        $this->postComment($this->user1['token'], 'Second');
        $this->tick();
        $this->assertRefused(ClaimRefused::NOT_COMPLETED, $this->claim($this->user1['token'], $this->quest($quest)));
        $this->postComment($this->user1['token'], 'Third');
        $this->tick();
        $this->assertSame(200, $this->claim($this->user1['token'], $this->quest($quest))->get_status());
        $this->assertSame(2, $this->rewards($profile, 'QUEST_REWARD'));
    }

    public function test_a_claim_that_raises_the_level_writes_the_promotion(): void
    {
        $profile = $this->user1['profile']->id;
        $quest = $this->addQuest(['criteria_targetCount' => 1, 'rewards_xp' => 100_000]);
        $this->postComment($this->user1['token'], 'Completes the quest');
        $this->tick();

        $claimed = $this->claim($this->user1['token'], $this->quest($quest));

        $this->assertSame(200, $claimed->get_status());
        $this->assertSame('Seed', $this->body($claimed)['newState']['level']['name']);
        $this->assertSame($this->levelId('Seed'), ($this->profileRow($profile) ?? [])['currentLevel']);
        $this->assertSame('Level Up: Seed', $this->lastDescription($profile));
    }

    public function test_there_is_no_claim_route_while_off_or_in_cloud_mode(): void
    {
        $this->postComment($this->user1['token'], 'Activity');
        $this->tick();
        update_option(OptionNames::MODE, 'cloud');
        $answer = $this->claim($this->user1['token'], ['type' => 'streak']);
        $this->assertSame(404, $answer->get_status());
        $this->assertSame('rest_no_route', $answer->get_data()['code'] ?? null);
        $this->assertSame(0, $this->rewards($this->user1['profile']->id, 'STREAK_BONUS'));

        update_option(OptionNames::MODE, 'local');
        $this->extensions = null;
        $this->assertSame(404, $this->claim($this->user1['token'], ['type' => 'streak'])->get_status());
    }

    /**
     * A claim body for a quest.
     *
     * @return array{type: string, id: string}
     */
    private function quest(string $id): array
    {
        return ['type' => 'quest', 'id' => $id];
    }

    /**
     * Checks a refusal's status and body (§5.1).
     */
    private function assertRefused(string $message, WP_REST_Response $answer): void
    {
        $this->assertSame(400, $answer->get_status(), (string) wp_json_encode($answer->get_data()));
        $this->assertSame(['success' => false, 'message' => $message], $answer->get_data());
    }

    /**
     * The member's state as the claim answers it (GET /gamification/me comes with task 7.6).
     *
     * @return array<string, mixed>
     */
    private function state(): array
    {
        return (array) json_decode((string) wp_json_encode($this->gamification->services()->state()->of(
            $this->user1['profile']->id,
            null,
            SqlDateTime::fromMilliseconds($this->clock->now)
        )), true);
    }

    /**
     * A quest of a state's `dailyQuests`.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function questIn(array $state, string $id): array
    {
        foreach ((array) $state['dailyQuests'] as $quest) {
            if (is_array($quest) && $id === $quest['id']) {
                return $quest;
            }
        }
        $this->fail('The quest is not listed.');
    }

    /**
     * Ledger rows of a type.
     */
    private function rewards(string $profileId, string $type): int
    {
        return count(array_filter(
            $this->ledger($profileId),
            static fn (array $row): bool => $type === $row[0]
        ));
    }

    /**
     * The description of the member's newest ledger row.
     */
    private function lastDescription(string $profileId): string
    {
        $db = $this->db();

        return (string) $db->get_var($db->prepare(
            'SELECT description FROM %i WHERE profile_id = %s ORDER BY created_at DESC, _id DESC LIMIT 1',
            $this->gamificationTables->name(GamificationTables::LEDGERS),
            $profileId
        ));
    }

    /**
     * Changes a member's gamification row.
     *
     * @param array<string, int|string> $values
     */
    private function setProfile(string $profileId, array $values): void
    {
        $this->db()->update(
            $this->gamificationTables->name(GamificationTables::PROFILES),
            $values,
            ['profile_id' => $profileId]
        );
    }

    /**
     * The outcomes of a member's processed events.
     *
     * @return list<array<string, mixed>>
     */
    private function outcomes(string $profileId): array
    {
        $db = $this->db();
        $rows = $db->get_col($db->prepare(
            'SELECT outcome FROM %i WHERE profile_id = %s AND processed_at IS NOT NULL ORDER BY occurred_at, _id',
            $this->gamificationTables->name(GamificationTables::EVENTS),
            $profileId
        ));

        return array_map(static fn (string $json): array => (array) json_decode($json, true), $rows);
    }
}
