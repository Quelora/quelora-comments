<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Posts;

/**
 * Keyset pagination of `/posts/{entity}/thread` in every order (specs/public-api.md §4.1 steps 4-6), and the hot
 * score of decisions D26 and D90 (specs/services.md §11), on the site's own object cache;
 * ThreadPaginationPersistentCacheTest runs the same cases on a persistent one.
 *
 * The thread holds the scenario's 2 top-level comments plus 78 more: varied likes, replies, trust and ages, and a
 * group of ten with identical values, whose equal scores only `_id` can order.
 */
class ThreadPaginationTest extends PostsTestCase
{
    private const TOP_LEVEL = 80;

    public function set_up(): void
    {
        parent::set_up();
        for ($i = 0; $i < self::TOP_LEVEL - 2; ++$i) {
            $tie = $i < 10;
            $this->comment('C' . $i, 0 === $i % 2 ? $this->user1 : $this->user2, 'Comment ' . $i, $tie
                ? -90 * 60000
                : -(($i * 37) % 600) * 60000 - $i * 1000, [
                    'likes' => $tie ? 2 : $i % 7,
                    'replies' => $tie ? 0 : $i % 3,
                    'trust' => $tie ? 0.0 : (float) ($i % 5) * 10,
                ]);
        }
    }

    public function test_smart_pages_repeat_and_skip_nothing_at_a_fixed_time(): void
    {
        $pages = $this->walk('smart', 6);

        $this->assertSame([true, true, true, true, true, false], array_column($pages, 'hasMore'));
        $comments = array_merge(...array_column($pages, 'list'));
        $ids = array_column($comments, '_id');
        $this->assertCount(self::TOP_LEVEL, $ids);
        $this->assertSame($ids, array_values(array_unique($ids)), 'No comment appears twice.');
        $this->assertSame(
            array_slice($ids, 0, 75),
            array_values(array_unique(array_slice($ids, 0, 75))),
            'The first five pages alone repeat nothing.'
        );
        // Each comment ranks after the previous one: a lower score, or the same score and a lower `_id`.
        for ($i = 1; $i < count($comments); ++$i) {
            [$previous, $current] = [$comments[$i - 1], $comments[$i]];
            $this->assertTrue(
                $current['rankingScore'] < $previous['rankingScore']
                || ($current['rankingScore'] === $previous['rankingScore'] && $current['_id'] < $previous['_id']),
                'Order at position ' . $i
            );
        }
        foreach ($comments as $comment) {
            $row = $this->rowById($comment['_id']);
            $this->assertEqualsWithDelta(
                $this->hot(
                    (int) $row['likesCount'],
                    (int) $row['repliesCount'],
                    (string) $row['created_at'],
                    (float) $row['trust_snapshot_initial_score']
                ),
                $comment['rankingScore'],
                1e-9
            );
        }
    }

    public function test_top_pages_follow_likes_then_id(): void
    {
        $comments = array_merge(...array_column($this->walk('top', 6), 'list'));

        $ids = array_column($comments, '_id');
        $this->assertSame($ids, array_values(array_unique($ids)));
        $this->assertCount(self::TOP_LEVEL, $ids);
        $expected = $comments;
        usort($expected, static fn (array $a, array $b): int => [$b['likes'], $b['_id']] <=> [$a['likes'], $a['_id']]);
        $this->assertSame(array_column($expected, '_id'), $ids);
    }

    public function test_newest_and_oldest_pages_follow_creation(): void
    {
        $newest = array_column(array_merge(...array_column($this->walk('newest', 6), 'list')), '_id');
        // Past the strict limiter's window (10 requests in 2 s), which counts with a persistent cache.
        $this->clock->advance(2000);
        $oldest = array_column(array_merge(...array_column($this->walk('oldest', 6), 'list')), '_id');

        $this->assertCount(self::TOP_LEVEL, array_unique($newest));
        $this->assertSame(array_reverse($newest), $oldest);
        $sorted = $newest;
        rsort($sorted);
        $this->assertSame($sorted, $newest, 'Ids are time-ordered, like the creation dates.');
    }

    public function test_newest_and_oldest_pages_skip_nothing_written_in_one_second(): void
    {
        // Ids of one second are not in creation order: each request draws its own random part, as the port's do.
        $second = intdiv($this->clock->now, 1000) - 30;
        for ($i = 0; $i < 16; ++$i) {
            $this->comment('S' . $i, $this->user1, 'Same second ' . $i, $second * 1000 - $this->clock->now + $i * 50, [
                'id' => sprintf('%08x%016x', $second, (($i * 7) % 16) + 1),
            ]);
        }
        $created = array_column(array_merge(...array_column($this->walk('newest', 7), 'list')), '_id');
        $this->clock->advance(2000);
        $oldest = array_column(array_merge(...array_column($this->walk('oldest', 7), 'list')), '_id');

        $this->assertCount(self::TOP_LEVEL + 16, array_unique($created));
        $this->assertSame(array_reverse($created), $oldest);
        $expected = array_map(static fn (int $i): string => 'S' . $i, range(15, 0, -1));
        $sameSecond = array_values(array_filter(array_map(
            fn (string $id): ?string => array_search($id, $this->vars, true) ?: null,
            $created
        ), static fn (?string $name): bool => null !== $name && str_starts_with($name, 'S')));
        $this->assertSame($expected, $sameSecond, 'Newest first by creation date within the second.');
    }

    public function test_an_unknown_smart_cursor_returns_the_first_page(): void
    {
        $first = $this->page('smart', null);

        $this->assertSame($first, $this->page('smart', self::UNKNOWN_ID));
    }

    public function test_include_last_starts_at_the_cursor_and_offers_no_more(): void
    {
        $first = $this->page('smart', null);
        $cursor = $first['list'][3]['_id'];

        $page = $this->page('smart', $cursor, true);

        $this->assertFalse($page['hasMore']);
        $this->assertCount(15, $page['list']);
        $this->assertSame(
            array_slice(array_column($first['list'], '_id'), 3),
            array_slice(array_column($page['list'], '_id'), 0, 12)
        );
    }

    public function test_the_score_matches_the_reference_vectors(): void
    {
        // specs/services.md §11.1: likes, replies, trust, age in hours, score. Decision D90 adds 1 to the signal,
        // so each score is the original's vector plus 1 / (hours + 2)^1.8 (0.287175, 0.661419, 2.866229, 0.058773
        // and 0.018653 before D90).
        $vectors = [[0, 0, 9, 0, 0.574349], [0, 0, 200, 0, 0.948594], [10, 2, 50, 1, 3.004644],
            [10, 2, 50, 24, 0.061611], [100, 20, 1000, 168, 0.018750], [0, 0, 0, 0, 0.287175]];
        foreach ($vectors as $index => [$likes, $replies, $trust, $hours, $score]) {
            $id = $this->comment('V' . $index, $this->user1, 'Vector ' . $index, -$hours * 3_600_000, [
                'likes' => $likes,
                'replies' => $replies,
                'trust' => (float) $trust,
            ]);
            $vectors[$index][] = $id;
        }
        $this->newRequest();

        $found = [];
        foreach ($this->walk('smart', 6) as $page) {
            foreach ($page['list'] as $comment) {
                $found[$comment['_id']] = $comment['rankingScore'];
            }
        }

        foreach ($vectors as [, , , , $score, $id]) {
            $this->assertEqualsWithDelta($score, $found[$id], 5e-7, 'Vector ' . $id);
        }
    }

    /**
     * Reads consecutive pages the way the widget does: each request sends the last id of the previous page, and
     * is a new request (memos empty) at the same fixed time.
     *
     * @return list<array{hasMore: bool, list: list<array<string, mixed>>}>
     */
    private function walk(string $sort, int $pages): array
    {
        $read = [];
        $cursor = null;
        for ($i = 0; $i < $pages; ++$i) {
            $this->newRequest();
            $page = $this->page($sort, $cursor);
            $read[] = $page;
            $last = end($page['list']);
            $cursor = false === $last ? null : $last['_id'];
        }

        return $read;
    }

    /**
     * @return array{hasMore: bool, list: list<array<string, mixed>>}
     */
    private function page(string $sort, ?string $cursor, bool $includeLast = false): array
    {
        $query = ['sort' => $sort];
        if (null !== $cursor) {
            $query['lastCommentId'] = $cursor;
        }
        if ($includeLast) {
            $query['includeLast'] = 'true';
        }
        $response = $this->dispatch('GET', '/posts/' . $this->post->entity . '/thread?' . http_build_query($query));
        $this->assertSame(200, $response->get_status());
        $body = $this->body($response);

        return ['hasMore' => $body['comments']['hasMore'], 'list' => $body['comments']['list']];
    }
}
