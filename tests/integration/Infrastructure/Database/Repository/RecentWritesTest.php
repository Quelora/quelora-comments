<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository;

use Quelora\Comments\Infrastructure\Database\Repository\RateEventRepository;
use Quelora\Comments\Infrastructure\Database\Repository\RecentWrites;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportSubmission;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateWindow;

/**
 * Covers the row counts that rate limit writes on sites without a persistent object cache (decision D70): every
 * table a public write adds rows to counts, by the writing profile only, within the window.
 */
final class RecentWritesTest extends RepositoryTestCase
{
    public function test_counts_the_rows_a_profile_wrote_in_every_table_since_each_instant(): void
    {
        $post = $this->makePost();
        $other = $this->makeProfile('other');
        $writer = $this->makeProfile('writer');
        $start = $this->clock->now;

        // makeComment() moves the clock 1 s after each comment: two rows, at start and start + 1 s.
        $comment = $this->makeComment($post, $writer);
        $this->makeComment($post, $writer, $comment);
        $this->likes()->toggle($writer->id, 'comment', $comment->id);
        $this->bookmarks()->toggle($writer->id, $post->id);
        $this->shares()->share($writer->id, $post->id);
        $this->blocks()->block($writer->id, $other->id, $other->author);
        $this->reports()->submit(new ReportSubmission(
            $comment->id,
            'comment',
            $writer->id,
            $post->id,
            $writer->id,
            'spam',
            null,
            'community'
        ));
        // Rows of someone else never count.
        $this->makeComment($post, $other);
        $this->likes()->toggle($other->id, 'comment', $comment->id);

        $counts = (new RecentWrites($this->db(), $this->tables))->countSince(
            $writer->author,
            [$start, $start + 1000, $start + 2000, $start + 60000]
        );

        $this->assertSame([7, 6, 5, 0], $counts);
    }

    public function test_an_author_without_a_profile_wrote_nothing(): void
    {
        $counts = (new RecentWrites($this->db(), $this->tables))->countSince(hash('sha256', '404'), [0, 1]);

        $this->assertSame([0, 0], $counts);
    }

    public function test_the_events_of_each_window_are_added_in_the_same_two_statements(): void
    {
        $post = $this->makePost();
        $writer = $this->makeProfile('writer');
        $start = $this->clock->now;
        $this->makeComment($post, $writer);
        $global = new RateWindow(str_repeat('d', 64), 1796428800);
        $strict = new RateWindow(str_repeat('e', 64), 1796428800);
        $events = new RateEventRepository($this->db(), $this->tables);
        $events->add([$global, $strict]);
        $events->add([$strict]);
        $writes = new RecentWrites($this->db(), $this->tables);

        $counts = [];
        $statements = $this->statements(static function () use ($writes, $writer, $start, $global, $strict, &$counts) {
            $counts = $writes->countSince($writer->author, [$start - 60000, $start], [$global, $strict]);
        });

        $this->assertSame([2, 3], $counts, 'One row, plus the events of each window.');
        $this->assertSame(2, $statements, 'As many statements as without events.');
    }

    public function test_an_author_without_a_profile_still_has_their_events(): void
    {
        $window = new RateWindow(str_repeat('f', 64), 1796428800);
        (new RateEventRepository($this->db(), $this->tables))->add([$window]);
        $writes = new RecentWrites($this->db(), $this->tables);

        $counts = [];
        $statements = $this->statements(static function () use ($writes, $window, &$counts) {
            $counts = $writes->countSince(
                hash('sha256', '404'),
                [0, 1],
                [$window, new RateWindow(str_repeat('f', 64), 1796428802)]
            );
        });

        $this->assertSame([1, 0], $counts);
        $this->assertSame(1, $statements);
    }

    /**
     * Statements the callback runs on the plugin's tables.
     */
    private function statements(callable $callback): int
    {
        $prefix = $this->db()->prefix . 'quelora_';
        $count = 0;
        $spy = static function (string $query) use ($prefix, &$count): string {
            if (str_contains($query, $prefix)) {
                ++$count;
            }

            return $query;
        };
        add_filter('query', $spy);
        try {
            $callback();
        } finally {
            remove_filter('query', $spy);
        }

        return $count;
    }
}
