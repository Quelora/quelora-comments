<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Posts;

use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\ThreadQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\ThreadSort;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;

/**
 * The `smart` order (the default) with the baseline of decision D90: `(1 + likes * 1.5 + replies * 2 +
 * log10(trust + 1)) / (hours + 2)^1.8`. Without engagement comments read newest first; engagement lifts a comment
 * for a limited time. Before D90 a comment without likes, replies or trust scored 0 at any age, so such comments
 * tied, fell back to `_id`, and sat below any older comment with one reply.
 *
 * Each case starts from the scenario's post emptied of its comments.
 */
final class SmartOrderTest extends PostsTestCase
{
    private const HOUR = 3_600_000;

    private const MINUTE = 60_000;

    public function set_up(): void
    {
        parent::set_up();
        $this->db()->query(
            $this->db()->prepare(
                'DELETE FROM %i WHERE post = %s',
                $this->table(TableRegistry::COMMENTS),
                $this->post->id
            )
        );
    }

    public function test_the_maintainers_thread_reads_newest_first_except_where_replies_lift_a_comment(): void
    {
        // The reported thread: a comment with one reply (8 h), a removed comment kept as the placeholder of its
        // reply (10 h), a comment from just now, a comment without replies (8 h) and an older one (1 day).
        $replied = $this->comment('REPLIED_8H', $this->user2, 'Eight hours, one reply', -8 * self::HOUR, [
            'replies' => 1,
        ]);
        $this->comment('REPLY_TO_8H', $this->user1, 'Reply', -7 * self::HOUR, ['parent' => 'REPLIED_8H']);
        $placeholder = $this->comment('REMOVED_10H', $this->user1, 'Removed', -10 * self::HOUR, [
            'replies' => 1,
            'visible' => false,
        ]);
        $this->comment('REPLY_TO_10H', $this->user2, 'Reply', -9 * self::HOUR, ['parent' => 'REMOVED_10H']);
        $now = $this->comment('NOW', $this->user2, 'Just now', 0);
        $plain = $this->comment('PLAIN_8H', $this->user1, 'Eight hours', -8 * self::HOUR - self::MINUTE);
        $day = $this->comment('DAY', $this->user2, 'One day', -24 * self::HOUR);

        $list = $this->thread([])['list'];

        $this->assertSame([$now, $replied, $placeholder, $plain, $day], array_column($list, '_id'));
        $this->assertFalse($list[2]['visible'], 'The removed comment is listed as a placeholder.');
        $this->assertStrictlyDecreasing(array_column($list, 'rankingScore'));
        $this->assertScoresMatchTheFormula($list);
    }

    public function test_a_thread_without_engagement_pages_exactly_as_newest(): void
    {
        // 20 comments, ages spread over two days, two of them created in the same millisecond (equal scores,
        // ordered by `_id` in both orders); two pages of 15.
        for ($i = 0; $i < 20; ++$i) {
            $age = 18 === $i ? 17 * 151 * self::MINUTE : (($i * 151) % 2880) * self::MINUTE;
            $this->comment('C' . $i, 0 === $i % 2 ? $this->user1 : $this->user2, 'Comment ' . $i, -$age);
        }

        $smart = $this->walk([]);
        $newest = $this->walk(['sort' => 'newest']);

        $this->assertSame([true, false], array_column($smart, 'hasMore'));
        $ids = array_column(array_merge(...array_column($smart, 'list')), '_id');
        $this->assertCount(20, $ids);
        $this->assertSame($ids, array_values(array_unique($ids)), 'No comment appears twice.');
        $this->assertSame(array_column(array_merge(...array_column($newest, 'list')), '_id'), $ids);
        $scores = array_column(array_merge(...array_column($smart, 'list')), 'rankingScore');
        $this->assertGreaterThan(0, min($scores), 'Every comment keeps a score above 0.');
    }

    public function test_a_like_lifts_a_comment_over_a_slightly_newer_one_but_not_over_a_much_newer_one(): void
    {
        $query = new ThreadQuery($this->db(), new TableRegistry($this->db()->prefix));
        $liked = $this->comment('LIKED', $this->user1, 'Liked', -self::HOUR, ['likes' => 1]);
        $slightlyNewer = $this->comment('SLIGHTLY_NEWER', $this->user2, 'Half an hour', -30 * self::MINUTE);

        // At 1 h old, a like (2.5 / 3^1.8) outranks a comment half an hour newer (1 / 2.5^1.8).
        $this->assertSame([$liked, $slightlyNewer], $this->ids($query, $this->clock->now));

        // Five hours later the liked comment is 6 h old (2.5 / 8^1.8): a comment from just now (1 / 2^1.8) is above
        // it. It still outranks the comment that is half an hour newer than itself.
        $this->clock->advance(5 * self::HOUR);
        $muchNewer = $this->comment('MUCH_NEWER', $this->user2, 'Just now', 0);

        $this->assertSame([$muchNewer, $liked, $slightlyNewer], $this->ids($query, $this->clock->now));
    }

    public function test_replies_and_nested_trees_use_the_same_formula(): void
    {
        $parent = $this->comment('PARENT', $this->user1, 'Parent', -12 * self::HOUR, ['replies' => 4]);
        $liked = $this->comment('R_LIKED_5H', $this->user2, 'Liked', -5 * self::HOUR, [
            'parent' => 'PARENT',
            'likes' => 1,
        ]);
        $older = $this->comment('R_4H', $this->user1, 'Four hours', -4 * self::HOUR, ['parent' => 'PARENT']);
        $newer = $this->comment('R_1H', $this->user2, 'One hour', -self::HOUR, ['parent' => 'PARENT']);
        $replied = $this->comment('R_REPLIED_6H', $this->user1, 'Two replies', -6 * self::HOUR, [
            'parent' => 'PARENT',
            'replies' => 2,
        ]);
        $oldChild = $this->comment('N_5H', $this->user2, 'Nested', -5 * self::HOUR, ['parent' => 'R_REPLIED_6H']);
        $newChild = $this->comment('N_2H', $this->user1, 'Nested', -2 * self::HOUR, ['parent' => 'R_REPLIED_6H']);
        // 1 / 3^1.8 > 5 / 8^1.8 > 2.5 / 7^1.8 > 1 / 6^1.8. Newest first would read R_1H, R_4H, R_LIKED_5H,
        // R_REPLIED_6H; the formula without the baseline put R_1H and R_4H, both at 0, last.
        $expected = [$newer, $replied, $liked, $older];

        $this->newRequest();
        $response = $this->dispatch('GET', '/posts/' . $this->post->entity . '/replies/' . $parent);
        $this->assertSame(200, $response->get_status());
        $replies = $this->body($response)['comments']['list'];
        $this->newRequest();
        $response = $this->dispatch('GET', '/posts/' . $this->post->entity . '/nested?commentId=' . $parent);
        $this->assertSame(200, $response->get_status());
        $nested = $this->body($response)['list'];

        $this->assertSame($expected, array_column($replies, '_id'));
        $this->assertScoresMatchTheFormula($replies);
        $this->assertSame($expected, array_column($nested, '_id'));
        $this->assertScoresMatchTheFormula($nested);
        $this->assertSame([$newChild, $oldChild], array_column($nested[1]['replies']['list'], '_id'));
        $this->assertScoresMatchTheFormula($nested[1]['replies']['list']);
    }

    /**
     * Ids of the post's first `smart` page as of a time, read from the repository (no cached body).
     *
     * @return list<string>
     */
    private function ids(ThreadQuery $query, int $asOfMs): array
    {
        $asOf = SqlDateTime::fromMilliseconds($asOfMs);
        $rows = $query->topLevel($this->post->id, ThreadSort::SMART, null, false, 16, $asOf);

        return array_map(static fn (CommentRecord $row): string => $row->id, $rows);
    }

    /**
     * Pages of `/thread` the way the widget reads them: each request sends the last id of the previous page.
     *
     * @param array<string, string> $query
     * @return list<array{hasMore: bool, list: list<array<string, mixed>>}>
     */
    private function walk(array $query): array
    {
        $pages = [];
        $cursor = null;
        do {
            $page = $this->thread($query + (null === $cursor ? [] : ['lastCommentId' => $cursor]));
            $pages[] = $page;
            $last = end($page['list']);
            $cursor = false === $last ? null : $last['_id'];
        } while ($page['hasMore'] && count($pages) < 5);

        return $pages;
    }

    /**
     * One `/thread` page for a guest, as a new request.
     *
     * @param array<string, string> $query
     * @return array{hasMore: bool, list: list<array<string, mixed>>}
     */
    private function thread(array $query): array
    {
        $this->newRequest();
        $response = $this->dispatch(
            'GET',
            '/posts/' . $this->post->entity . '/thread' . ([] === $query ? '' : '?' . http_build_query($query))
        );
        $this->assertSame(200, $response->get_status());
        $body = $this->body($response);

        return ['hasMore' => $body['comments']['hasMore'], 'list' => $body['comments']['list']];
    }

    /**
     * @param list<float|int> $scores
     */
    private function assertStrictlyDecreasing(array $scores): void
    {
        for ($i = 1; $i < count($scores); ++$i) {
            $this->assertLessThan($scores[$i - 1], $scores[$i], 'Score at position ' . $i);
        }
    }

    /**
     * Each comment's `rankingScore` is the D90 hot score of its row at the test clock.
     *
     * @param list<array<string, mixed>> $comments
     */
    private function assertScoresMatchTheFormula(array $comments): void
    {
        foreach ($comments as $comment) {
            $row = $this->rowById((string) $comment['_id']);
            $this->assertEqualsWithDelta(
                $this->hot(
                    (int) $row['likesCount'],
                    (int) $row['repliesCount'],
                    (string) $row['created_at'],
                    (float) $row['trust_snapshot_initial_score']
                ),
                $comment['rankingScore'],
                1e-9,
                'rankingScore of ' . $comment['_id']
            );
        }
    }
}
