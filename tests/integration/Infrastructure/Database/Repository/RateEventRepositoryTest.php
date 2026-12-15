<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository;

use Quelora\Comments\Infrastructure\Database\Repository\RateEventRepository;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateWindow;

/**
 * Covers the rate events table (decision D88): one upsert counts an event in every window it is given, one read
 * returns each window's count in order, and old windows are deleted in limited batches.
 */
final class RateEventRepositoryTest extends RepositoryTestCase
{
    public function test_an_event_is_counted_in_each_window_with_one_statement(): void
    {
        $events = new RateEventRepository($this->db(), $this->tables);
        $global = new RateWindow(str_repeat('a', 64), 1796428800);
        $strict = new RateWindow(str_repeat('b', 64), 1796428802);
        $other = new RateWindow(str_repeat('a', 64), 1796428860);

        $statements = $this->statements(static fn () => $events->add([$global, $strict]));
        $events->add([$global, $strict]);
        $events->add([$strict]);

        $this->assertSame(1, $statements, 'One upsert for every window of the event.');
        $this->assertSame(1, $this->statements(static fn () => $events->counts([$strict, $other, $global])));
        $this->assertSame([3, 0, 2], $events->counts([$strict, $other, $global]));
        $this->assertSame([], $events->counts([]));
    }

    public function test_old_windows_are_deleted_in_batches(): void
    {
        $events = new RateEventRepository($this->db(), $this->tables);
        foreach ([100, 110, 120, 130, 200] as $start) {
            $events->add([new RateWindow(str_repeat('c', 64), $start)]);
        }

        $this->assertSame(2, $events->deleteBefore(150, 2));
        $this->assertSame(2, $events->deleteBefore(150, 2));
        $this->assertSame(0, $events->deleteBefore(150, 2));
        $this->assertSame([1], $events->counts([new RateWindow(str_repeat('c', 64), 200)]), 'A recent window stays.');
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
