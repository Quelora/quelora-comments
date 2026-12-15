<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Stats;

use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Tests\Contract\Harness\Fixture;

/**
 * T1–T4 (specs/admin-api.md §3.4, §3.5) against the golden fixtures, on the scenario they were recorded on
 * (StatsTestCase).
 *
 * Documented differences, applied to the expected bodies:
 * - `totalUsers` is 2, not 3: the recordings counted the profile the reference created for an invalid token, which
 *   the port never creates (UsersContractTest), and the port counts members (SiteStatsController).
 * - `statsByHour` and `postStatsByHour` were recorded empty: the reference's hourly rollup was not running. The port
 *   derives the hours from the stored rows (HourlyActivityQuery; specs/data-model.md §2 keeps the original's hourly
 *   counters for version 2), so the expected hours are those of the scenario's comments and likes.
 */
final class StatsContractTest extends StatsTestCase
{
    public function test_the_dashboard_figures_answer_as_recorded(): void
    {
        $this->assertAdminRecorded('stats/get', function (Fixture $fixture): void {
            $fixture->responseBody->totalUsers = 2;
            $fixture->responseBody->statsByHour = $this->siteHours();
        });
    }

    public function test_an_empty_range_answers_as_recorded(): void
    {
        $this->assertAdminRecorded('stats/get-empty-range', static function (Fixture $fixture): void {
            $fixture->responseBody->totalUsers = 2;
        });
    }

    public function test_the_post_list_answers_as_recorded(): void
    {
        $this->assertAdminRecorded('stats/posts-list');
        $this->assertAdminRecorded('stats/posts-list-default-sort');
    }

    public function test_a_post_answers_as_recorded(): void
    {
        $this->assertAdminRecorded('stats/post', function (Fixture $fixture): void {
            $fixture->responseBody->postStatsByHour = $this->postHours();
        });
    }

    public function test_an_invalid_or_unknown_post_answers_as_recorded(): void
    {
        $this->assertAdminRecorded('stats/post-invalid-entity');
        $this->assertAdminRecorded('stats/post-unknown');
    }

    public function test_the_token_usage_answers_as_recorded(): void
    {
        $this->assertAdminRecorded('stats/moderation-analytics');
        $this->assertAdminRecorded('stats/moderation-analytics-filtered');
    }

    /**
     * The scenario's hours: its comments and replies (all on the first post) and its comment likes.
     *
     * @return list<object>
     */
    private function siteHours(): array
    {
        $comments = $this->columnOf(TableRegistry::COMMENTS, 'created_at', [], 'parent IS NULL');
        $replies = $this->columnOf(TableRegistry::COMMENTS, 'created_at', [], 'parent IS NOT NULL');

        return $this->hours($comments, $replies, $this->columnOf(TableRegistry::PROFILE_LIKES, 'created_at'));
    }

    /**
     * The first post's hours: the scenario's comments are all on it, and so are the liked comments.
     *
     * @return list<object>
     */
    private function postHours(): array
    {
        $this->assertCount(0, $this->columnOf(TableRegistry::COMMENTS, '_id', ['post' => $this->post2->id]));

        return $this->siteHours();
    }

    /**
     * The expected hourly rows of comments, replies and likes created at the dates.
     *
     * @param list<string> $commentDates
     * @param list<string> $replyDates
     * @param list<string> $likeDates
     * @return list<object>
     */
    private function hours(array $commentDates, array $replyDates, array $likeDates): array
    {
        $comments = self::perHour($commentDates);
        $replies = self::perHour($replyDates);
        $likes = self::perHour($likeDates);
        $hours = array_unique([...array_keys($comments), ...array_keys($replies), ...array_keys($likes)]);
        sort($hours);

        return array_map(static fn (string $hour): object => (object) [
            'commentsAdded' => $comments[$hour] ?? 0,
            'dateHour' => $hour,
            'likesAdded' => $likes[$hour] ?? 0,
            'likesRemoved' => 0,
            'repliesAdded' => $replies[$hour] ?? 0,
            'sharesAdded' => 0,
        ], $hours);
    }
}
