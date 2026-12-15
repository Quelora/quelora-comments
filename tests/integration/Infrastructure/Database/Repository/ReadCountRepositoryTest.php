<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository;

use Quelora\Comments\Infrastructure\Database\Repository\RateEventRepository;
use Quelora\Comments\Infrastructure\Database\Repository\ReadCountRepository;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateWindow;
use Quelora\Comments\Infrastructure\Http\RateLimit\ReadBucket;

/**
 * Covers the comment list reads per address in the rate events table (decision D140): one statement reads an
 * address's minute and hour, one upsert counts a read in the address's row of the minute (one row per address and
 * minute), record() never lowers a count, the "top readers" list, and the prune of read rows apart from the others.
 */
final class ReadCountRepositoryTest extends RepositoryTestCase
{
    /** The start of an hour, epoch seconds. */
    private const HOUR = 1796428800;

    public function test_one_upsert_per_read_into_one_row_per_address_and_minute(): void
    {
        $reads = new ReadCountRepository($this->db(), $this->tables);
        $bucket = (string) ReadBucket::of('203.0.113.7');

        $statements = $this->statements(static fn () => $reads->add($bucket, self::HOUR + 60));
        $reads->add($bucket, self::HOUR + 60);
        $reads->add($bucket, self::HOUR + 60);
        $reads->add($bucket, self::HOUR);
        $reads->add($bucket, self::HOUR - 60);
        $reads->add((string) ReadBucket::of('203.0.113.8'), self::HOUR + 60);

        $this->assertSame(1, $statements, 'One upsert per read.');
        $this->assertSame(1, $this->statements(static fn () => $reads->counts($bucket, self::HOUR + 60, self::HOUR)));
        $this->assertSame([3, 4], $reads->counts($bucket, self::HOUR + 60, self::HOUR), 'The minute and its hour.');
        $this->assertSame([0, 4], $reads->counts($bucket, self::HOUR + 120, self::HOUR));
        $this->assertSame([0, 0], $reads->counts((string) ReadBucket::of('2001:db8::1'), self::HOUR, self::HOUR));
        $rows = (int) $this->db()->get_var($this->db()->prepare(
            'SELECT COUNT(*) FROM %i WHERE bucket = %s',
            $this->tables->name('quelora_rate_events'),
            $bucket
        ));
        $this->assertSame(3, $rows, 'One row per minute with reads.');
    }

    public function test_a_sampled_write_adds_the_reads_it_stands_for(): void
    {
        $reads = new ReadCountRepository($this->db(), $this->tables);
        $bucket = (string) ReadBucket::of('203.0.113.7');

        $this->assertSame(1, $this->statements(static fn () => $reads->add($bucket, self::HOUR, 10)));
        $reads->add($bucket, self::HOUR, 10);
        $reads->add($bucket, self::HOUR);
        $reads->add($bucket, self::HOUR, 0);

        $this->assertSame([22, 22], $reads->counts($bucket, self::HOUR, self::HOUR), 'A count below 1 adds one.');
    }

    public function test_record_raises_a_count_and_never_lowers_it(): void
    {
        $reads = new ReadCountRepository($this->db(), $this->tables);
        $bucket = (string) ReadBucket::of('2001:db8::1');

        $this->assertSame(1, $this->statements(static fn () => $reads->record($bucket, self::HOUR, 10)));
        $reads->record($bucket, self::HOUR, 20);
        $reads->record($bucket, self::HOUR, 10);

        $this->assertSame([20, 20], $reads->counts($bucket, self::HOUR, self::HOUR));
    }

    public function test_the_top_readers_since_an_instant(): void
    {
        $reads = new ReadCountRepository($this->db(), $this->tables);
        foreach (['203.0.113.7' => 5, '2001:db8::1' => 9, '198.51.100.1' => 2] as $address => $count) {
            for ($i = 0; $i < $count; ++$i) {
                $reads->add((string) ReadBucket::of($address), self::HOUR + ($i % 2) * 60);
            }
        }
        $reads->record((string) ReadBucket::of('198.51.100.1'), self::HOUR - 3600, 500);
        (new RateEventRepository($this->db(), $this->tables))->add([new RateWindow(str_repeat('f', 64), self::HOUR)]);

        $this->assertSame([
            ['address' => '2001:db8::/64', 'reads' => 9, 'lastMinute' => self::HOUR + 60],
            ['address' => '203.0.113.7', 'reads' => 5, 'lastMinute' => self::HOUR + 60],
            ['address' => '198.51.100.1', 'reads' => 2, 'lastMinute' => self::HOUR + 60],
        ], $reads->topReaders(self::HOUR), 'Only reads since the instant, and no limiter row.');
        $this->assertSame('198.51.100.1', $reads->topReaders(self::HOUR - 3600, 1)[0]['address']);
    }

    public function test_the_prune_keeps_read_rows_apart(): void
    {
        $events = new RateEventRepository($this->db(), $this->tables);
        $reads = new ReadCountRepository($this->db(), $this->tables);
        $events->add([new RateWindow(str_repeat('d', 64), self::HOUR)]);
        $reads->add((string) ReadBucket::of('203.0.113.7'), self::HOUR);

        $this->assertSame(1, $events->deleteBefore(self::HOUR + 1, 10), 'The limiter row only.');
        $this->assertSame([1, 1], $reads->counts((string) ReadBucket::of('203.0.113.7'), self::HOUR, self::HOUR));
        $this->assertSame(1, $events->deleteBefore(self::HOUR + 1, 10, true), 'Then the read row.');
        $this->assertSame([0, 0], $reads->counts((string) ReadBucket::of('203.0.113.7'), self::HOUR, self::HOUR));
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
