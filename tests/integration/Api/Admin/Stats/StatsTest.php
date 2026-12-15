<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Stats;

use Quelora\Comments\Domain\Moderation\TokenUsage;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;

/**
 * What the statistics count (specs/admin-api.md T1–T4): the posts of the range, the interactions of each hour from
 * the stored rows, the sort whitelist, the range rule and its cap, and the recorded token usage.
 */
final class StatsTest extends StatsTestCase
{
    private const HOUR_MS = 3_600_000;

    public function test_the_hours_count_comments_replies_likes_and_shares_of_the_range(): void
    {
        $base = intdiv($this->clock->now, self::HOUR_MS) * self::HOUR_MS - 10 * self::DAY_MS;
        $this->clearInteractions();
        $this->storeComment('c1', null, $base + 60_000);
        $this->storeComment('c2', null, $base + 120_000);
        $this->storeComment('r1', 'c1', $base + 180_000);
        $this->storeComment('r2', 'c1', $base + self::HOUR_MS + 60_000);
        $this->storeLike('l1', 'comment', $this->idOf('c1'), $base + 240_000);
        $this->storeLike('l2', 'post', $this->post->id, $base + 2 * self::HOUR_MS);
        $this->storeShare('s1', $this->post->id, $base + 2 * self::HOUR_MS + 1);
        // Outside the range, and on the other post.
        $this->storeComment('old', null, $base - 1);
        $this->storeShare('s2', $this->post2->id, $base + 2 * self::HOUR_MS + 2);
        // A day: a shorter range would be widened to one (§3.4).
        $range = ['dateFrom' => self::iso($base), 'dateTo' => self::iso($base + self::DAY_MS)];
        $hour = static fn (int $ms): string => gmdate('Y-m-d H', intdiv($ms, 1000));

        $site = $this->admin('GET', '/stats/get', $range)->get_data();
        $post = $this->admin('GET', '/stats/get/post/' . $this->post->entity, $range)->get_data();

        $this->assertSame([
            self::hour($hour($base), 2, 1, 1, 0),
            self::hour($hour($base + self::HOUR_MS), 0, 1, 0, 0),
            self::hour($hour($base + 2 * self::HOUR_MS), 0, 0, 1, 2),
        ], $site['statsByHour']);
        $this->assertSame([
            self::hour($hour($base), 2, 1, 1, 0),
            self::hour($hour($base + self::HOUR_MS), 0, 1, 0, 0),
            self::hour($hour($base + 2 * self::HOUR_MS), 0, 0, 1, 1),
        ], $post['postStatsByHour']);
        $this->assertSame(['from' => self::iso($base), 'to' => self::iso($base + self::DAY_MS)], $site['dateRange']);
    }

    public function test_the_totals_count_the_posts_created_in_the_range_in_any_state(): void
    {
        $this->posts()->moveToTrash($this->post2->id, 1);
        $range = ['dateFrom' => self::iso($this->clock->now - 2 * self::DAY_MS - 1)];

        $site = $this->admin('GET', '/stats/get', $range)->get_data();
        $list = $this->admin('GET', '/stats/get/posts/list', $range)->get_data();

        $this->assertSame(3, $site['totalPosts']);
        $this->assertSame(1, $site['totalComments']);
        $this->assertSame(1, $site['totalLikes']);
        $this->assertSame(0, $site['totalShares']);
        $this->assertSame(2, $site['totalUsers']);
        $this->assertSame(2, $list['pagination']['totalPosts'], 'The list holds active posts only.');
        $this->assertSame([self::ENTITY_4, self::ENTITY_3], array_column($list['data'], 'entity'));
    }

    public function test_the_list_sorts_by_whitelisted_columns_only_and_pages(): void
    {
        $list = '/stats/get/posts/list';
        $byTitle = $this->admin('GET', $list, ['sortBy' => 'title', 'sortOrder' => 'asc'])->get_data();
        $unknown = $this->admin('GET', $list, ['sortBy' => 'deletion_status`; --'])->get_data();
        $comments = $this->admin('GET', $list, ['sortBy' => 'commentCount'])->get_data();
        $page = $this->admin('GET', $list, ['limit' => '3', 'page' => '2'])->get_data();
        $capped = $this->admin('GET', $list, ['limit' => '1000'])->get_data();

        $this->assertSame([
            'Contract fixture post',
            'Contract fixture post four',
            'Contract fixture post three (edited)',
            'Contract fixture post two',
        ], array_column($byTitle['data'], 'title'));
        $this->assertSame(
            [self::ENTITY_4, self::ENTITY_3, $this->post2->entity, $this->post->entity],
            array_column($unknown['data'], 'entity'),
            'An unknown column sorts by views, then by _id.'
        );
        $this->assertSame([5, 1, 0, 0], array_column($comments['data'], 'commentCount'));
        $this->assertSame([$this->post->entity], array_column($page['data'], 'entity'));
        $this->assertSame(
            ['totalPosts' => 4, 'currentPage' => 2, 'totalPages' => 2, 'limit' => 3],
            $page['pagination']
        );
        $this->assertSame(100, $capped['pagination']['limit']);
    }

    public function test_a_post_without_title_answers_the_original_placeholder(): void
    {
        $this->db()->update($this->table(TableRegistry::POSTS), ['title' => null, 'link' => null], [
            'entity' => self::ENTITY_4,
        ]);

        $list = $this->admin('GET', '/stats/get/posts/list')->get_data();

        $this->assertSame('(Sin título)', $list['data'][0]['title']);
        $this->assertNull($list['data'][0]['link']);
    }

    public function test_a_trashed_post_still_answers_its_figures(): void
    {
        $this->posts()->moveToTrash($this->post->id, 1);
        $upper = strtoupper($this->post->entity);

        $response = $this->admin('GET', '/stats/get/post/' . $upper);

        $this->assertSame(200, $response->get_status());
        $this->assertSame($this->post->entity, $response->get_data()['entityId']);
        $this->assertSame(['comments' => 5, 'likes' => 1, 'shares' => 1], $response->get_data()['interactionTotals']);
        $this->assertSame([], $response->get_data()['geoStats']);
    }

    public function test_the_range_follows_the_original_rule_and_is_capped(): void
    {
        $now = $this->clock->now;
        $range = fn (array $query): array => $this->admin('GET', '/stats/get', $query)->get_data()['dateRange'];

        $this->assertSame(['from' => self::iso($now - 7 * self::DAY_MS), 'to' => self::iso($now)], $range([]));
        $this->assertSame(
            ['from' => self::iso($now - 7 * self::DAY_MS), 'to' => self::iso($now)],
            $range(['dateFrom' => self::iso($now + 1000)]),
            'A start after the end takes the last seven days.'
        );
        $this->assertSame(
            ['from' => self::iso($now - self::DAY_MS), 'to' => self::iso($now)],
            $range(['dateFrom' => self::iso($now - 1000)]),
            'A range shorter than a day is widened to one.'
        );
        $this->assertSame(
            ['from' => self::iso($now - 366 * self::DAY_MS), 'to' => self::iso($now)],
            $range(['dateFrom' => '2000-01-01T00:00:00.000Z']),
            'A range longer than 366 days is cut.'
        );
    }

    public function test_the_token_usage_answers_the_recorded_days_providers_and_tasks(): void
    {
        $usage = new TokenUsage(new WordPressOptionStore(), $this->clock);
        $usage->record('openai', 'gpt-4o-mini', 'moderation', 100, 20, 120);
        $usage->record('gemini', 'gemini-2.0-flash', 'moderation', 10, 5, 15);
        $this->clock->advance(-2 * self::DAY_MS);
        $usage->record('openai', 'gpt-4o-mini', 'nolan_analysis', 50, 10, 60);
        $this->clock->advance(2 * self::DAY_MS);
        $today = gmdate('Y-m-d', intdiv($this->clock->now, 1000));
        $before = gmdate('Y-m-d', intdiv($this->clock->now - 2 * self::DAY_MS, 1000));

        $all = $this->admin('GET', '/stats/get/moderation-analytics')->get_data();
        $openai = $this->admin('GET', '/stats/get/moderation-analytics', ['provider' => 'openai'])->get_data();
        $task = $this->admin('GET', '/stats/get/moderation-analytics', ['taskType' => 'moderation'])->get_data();
        $lastDay = $this->admin('GET', '/stats/get/moderation-analytics', [
            'dateFrom' => self::iso($this->clock->now - self::DAY_MS),
        ])->get_data();

        $this->assertSame(
            ['_id' => null, 'totalTokens' => 195, 'promptTokens' => 160, 'completionTokens' => 35],
            $all['totals']
        );
        $this->assertSame([
            ['date' => $before, 'totalTokens' => 60, 'promptTokens' => 50, 'completionTokens' => 10],
            ['date' => $today, 'totalTokens' => 135, 'promptTokens' => 110, 'completionTokens' => 25],
        ], $all['timeSeries']);
        $this->assertSame(
            [['_id' => 'openai', 'totalTokens' => 180], ['_id' => 'gemini', 'totalTokens' => 15]],
            $all['byProvider']
        );
        $this->assertSame(
            [['_id' => 'moderation', 'totalTokens' => 135], ['_id' => 'nolan_analysis', 'totalTokens' => 60]],
            $all['byTask']
        );
        $this->assertSame(180, $openai['totals']['totalTokens']);
        $this->assertSame(135, $task['totals']['totalTokens']);
        $this->assertSame(135, $lastDay['totals']['totalTokens']);
    }

    /**
     * Removes the scenario's comments and likes.
     */
    private function clearInteractions(): void
    {
        foreach ([TableRegistry::COMMENTS, TableRegistry::PROFILE_LIKES, TableRegistry::PROFILE_SHARES] as $table) {
            $this->db()->query($this->db()->prepare('DELETE FROM %i', $this->table($table)));
        }
    }

    /**
     * Stores a comment of the first post. These inserts name the `%s` format: WordPress types `parent` and
     * `post_id` as numbers by default.
     */
    private function storeComment(string $name, ?string $parent, int $ms): void
    {
        $this->assertNotFalse($this->db()->insert($this->table(TableRegistry::COMMENTS), [
            '_id' => $this->idOf($name),
            'post' => $this->post->id,
            'entity' => $this->post->entity,
            'parent' => null === $parent ? null : $this->idOf($parent),
            'profile_id' => $this->user1['profile']->id,
            'author' => $this->user1['profile']->author,
            'text' => 'Comment ' . $name,
            'created_at' => SqlDateTime::fromMilliseconds($ms),
            'updated_at' => SqlDateTime::fromMilliseconds($ms),
        ], '%s'));
    }

    private function storeLike(string $name, string $type, string $target, int $ms): void
    {
        $this->assertNotFalse($this->db()->insert($this->table(TableRegistry::PROFILE_LIKES), [
            '_id' => $this->idOf($name),
            'profile_id' => $this->user1['profile']->id,
            'fk_id' => $target,
            'fk_type' => $type,
            'created_at' => SqlDateTime::fromMilliseconds($ms),
        ], '%s'));
    }

    private function storeShare(string $name, string $post, int $ms): void
    {
        $this->assertNotFalse($this->db()->insert($this->table(TableRegistry::PROFILE_SHARES), [
            '_id' => $this->idOf($name),
            'profile_id' => $this->user1['profile']->id,
            'post_id' => $post,
            'created_at' => SqlDateTime::fromMilliseconds($ms),
        ], '%s'));
    }

    private function idOf(string $name): string
    {
        return substr(hash('sha256', 'stats-row-' . $name), 0, 24);
    }

    /**
     * @return array{dateHour: string, likesAdded: int, likesRemoved: int, sharesAdded: int, commentsAdded: int,
     *               repliesAdded: int}
     */
    private static function hour(string $dateHour, int $comments, int $replies, int $likes, int $shares): array
    {
        return [
            'dateHour' => $dateHour,
            'likesAdded' => $likes,
            'likesRemoved' => 0,
            'sharesAdded' => $shares,
            'commentsAdded' => $comments,
            'repliesAdded' => $replies,
        ];
    }

    private static function iso(int $ms): string
    {
        return gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)) . sprintf('.%03dZ', $ms % 1000);
    }
}
