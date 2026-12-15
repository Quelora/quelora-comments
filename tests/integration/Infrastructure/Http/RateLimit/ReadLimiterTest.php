<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Http\RateLimit;

use Closure;
use Quelora\Comments\Infrastructure\Cache\ObjectCache;
use Quelora\Comments\Infrastructure\Http\RateLimit\CounterStore;
use Quelora\Comments\Infrastructure\Http\RateLimit\ReadBucket;
use Quelora\Comments\Infrastructure\Http\RateLimit\ReadLimiter;
use Quelora\Comments\Infrastructure\Http\RateLimit\ReadLimits;
use Quelora\Comments\Infrastructure\Http\RawResponse;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryCounters;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryPersistentCache;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryReadCounts;
use WP_UnitTestCase;

/**
 * Covers the read limits (decision D140) in their three places: the rate events table (one read, then one upsert of
 * the address's row of the minute per admitted read, nothing written for a refused one; sampled below half of the
 * limits), APCu and a persistent object cache (no statement except the per-address list's upsert at each multiple of
 * the step); the 429 answer with `Retry-After`; the minute and hour windows; and limits turned off. With doubles; an
 * integration test only because the 429 answer is a WP_REST_Response. The tests before the sampling ones count every
 * read (sample rate 1), so their counts are exact.
 */
final class ReadLimiterTest extends WP_UnitTestCase
{
    /** The start of an hour (and so of a minute). */
    private const START = 1796428800000;

    private const IP = '203.0.113.7';

    private FixedClock $clock;

    private InMemoryReadCounts $rows;

    private ReadLimits $limits;

    public function set_up(): void
    {
        parent::set_up();
        $this->clock = new FixedClock(self::START);
        $this->rows = new InMemoryReadCounts();
        $this->limits = new ReadLimits(20, 50);
        add_filter(ReadLimiter::SAMPLE_FILTER, static fn (): int => 1);
    }

    public function test_without_a_cache_or_apcu_the_table_counts_one_upsert_per_admitted_read(): void
    {
        $limiter = $this->limiter(new InMemoryPersistentCache($this->clock, false), null);
        $this->assertSame(ReadLimiter::MODE_DATABASE, $limiter->mode());

        for ($i = 1; $i <= 20; ++$i) {
            $this->assertNull($limiter->admit(self::IP), 'Read ' . $i);
        }
        $refused = $limiter->admit(self::IP);
        $refusedAgain = $limiter->admit(self::IP);

        $minute = intdiv(self::START, 1000);
        $bucket = 'read:cb007107';
        $this->assertSame([$bucket . '@' . $minute => 20], $this->rows->rows, 'One row for the address and minute.');
        $this->assertSame(array_fill(0, 20, [$bucket, $minute]), $this->rows->writes, 'One upsert per admitted read.');
        $this->assertSame(20 * 2 + 2, $this->rows->statements, 'A refused read is one statement, no write.');
        $this->assertRefused($refused, 20, 60);
        $this->assertRefused($refusedAgain, 20, 60);
    }

    public function test_the_bucket_writes_of_one_address_in_one_minute_hit_one_row(): void
    {
        $limiter = $this->limiter(new InMemoryPersistentCache($this->clock, false), null);

        for ($i = 0; $i < 6; ++$i) {
            $limiter->admit(self::IP);
            $this->clock->advance(10000);
        }
        $limiter->admit('::ffff:' . self::IP);

        $this->assertSame(
            [
                'read:cb007107@' . intdiv(self::START, 1000) => 6,
                'read:cb007107@' . (intdiv(self::START, 1000) + 60) => 1,
            ],
            $this->rows->rows,
            'Reads 1 to 6 share the first minute, the seventh (the same address, IPv4-mapped) starts the second.'
        );
    }

    public function test_the_retry_after_is_the_rest_of_the_window(): void
    {
        $limiter = $this->limiter(new InMemoryPersistentCache($this->clock, false), null);
        $this->clock->advance(15500);
        for ($i = 0; $i < 20; ++$i) {
            $limiter->admit(self::IP);
        }

        $this->assertRefused($limiter->admit(self::IP), 20, 45, 'The minute ends in 44.5 s, rounded up.');

        $this->clock->advance(44500);
        $this->assertNull($limiter->admit(self::IP), 'A new minute admits again.');
    }

    public function test_the_hour_limit_sums_the_hours_minutes(): void
    {
        $limiter = $this->limiter(new InMemoryPersistentCache($this->clock, false), null);
        for ($minute = 0; $minute < 3; ++$minute) {
            for ($i = 0; $i < 20; ++$i) {
                $this->assertNull($limiter->admit(self::IP), sprintf('Minute %d, read %d', $minute, $i));
                if (2 === $minute && 9 === $i) {
                    break 2;
                }
            }
            $this->clock->advance(60000);
        }

        // 50 reads in the hour: the 51st waits for the next hour, 57 minutes and 50 s away (rounded up).
        $this->clock->advance(10000);
        $this->assertRefused($limiter->admit(self::IP), 50, 3600 - 130);
        $this->assertRefused($limiter->admit(self::IP), 50, 3600 - 130);
        $this->assertNull($limiter->admit('203.0.113.8'), 'Another address has its own counts.');
    }

    public function test_with_apcu_nothing_is_written_until_the_step(): void
    {
        $apcu = new InMemoryCounters($this->clock);
        $limiter = $this->limiter(new InMemoryPersistentCache($this->clock, false), $apcu);
        $this->assertSame(ReadLimiter::MODE_APCU, $limiter->mode());

        for ($i = 1; $i <= ReadLimiter::CHART_STEP - 1; ++$i) {
            $this->assertNull($limiter->admit(self::IP));
        }
        $this->assertSame(0, $this->rows->statements, 'Below the step: no statement at all.');

        for ($i = ReadLimiter::CHART_STEP; $i <= 20; ++$i) {
            $this->assertNull($limiter->admit(self::IP), 'Read ' . $i);
        }
        $this->assertRefused($limiter->admit(self::IP), 20, 60);

        $minute = intdiv(self::START, 1000);
        $this->assertSame([['read:cb007107', $minute], ['read:cb007107', $minute]], $this->rows->writes);
        $this->assertSame(['read:cb007107@' . $minute => 20], $this->rows->rows, 'The listed count at 20.');
        $this->assertSame(2, $this->rows->statements, 'Two upserts for 21 reads, no read of the table.');
        $this->assertSame(21, $apcu->counters['rl:read-m:cb007107:' . $minute]['count'], 'Refused reads count too.');
    }

    public function test_with_apcu_the_hour_limit_and_the_counters_lifetimes(): void
    {
        $apcu = new InMemoryCounters($this->clock);
        $limiter = $this->limiter(new InMemoryPersistentCache($this->clock, false), $apcu);
        for ($minute = 0; $minute < 5; ++$minute) {
            for ($i = 0; $i < 10; ++$i) {
                $this->assertNull($limiter->admit(self::IP));
            }
            $this->clock->advance(60000);
        }

        $this->assertRefused($limiter->admit(self::IP), 50, 3600 - 300);
        $minute = intdiv(self::START, 1000);
        $this->assertSame(self::START + 120000, $apcu->counters['rl:read-m:cb007107:' . $minute]['expires']);
        $this->assertSame(self::START + 3660000, $apcu->counters['rl:read-h:cb007107:' . $minute]['expires']);
    }

    public function test_a_persistent_object_cache_comes_first(): void
    {
        $cache = new InMemoryPersistentCache($this->clock);
        $apcu = new InMemoryCounters($this->clock);
        $limiter = $this->limiter($cache, $apcu);
        $this->assertSame(ReadLimiter::MODE_OBJECT_CACHE, $limiter->mode());

        for ($i = 1; $i <= 20; ++$i) {
            $this->assertNull($limiter->admit(self::IP));
        }
        $this->assertRefused($limiter->admit(self::IP), 20, 60);

        $this->assertSame([], $apcu->counters, 'APCu is not used.');
        $this->assertSame(2, $cache->count('rl:read-'), 'The minute and hour counters.');
        $this->assertSame(2, $this->rows->statements, 'The upserts at 10 and 20.');
    }

    public function test_limits_turned_off_or_no_address_count_nothing(): void
    {
        $this->limits = new ReadLimits(0, 0);
        $limiter = $this->limiter(new InMemoryPersistentCache($this->clock, false), null);
        for ($i = 0; $i < 100; ++$i) {
            $this->assertNull($limiter->admit(self::IP));
        }
        $this->assertSame(0, $this->rows->statements);

        $this->limits = new ReadLimits(20, 0);
        for ($i = 0; $i < 30; ++$i) {
            $this->assertNull($limiter->admit(''));
        }
        $this->assertSame(0, $this->rows->statements, 'No address, nothing counted.');

        for ($i = 0; $i < 20; ++$i) {
            $limiter->admit(self::IP);
        }
        $this->assertRefused($limiter->admit(self::IP), 20, 60);
        $this->limits = new ReadLimits(0, 1000);
        $this->assertNull($limiter->admit(self::IP), 'Only the hour limit is left, and it has room.');
    }

    public function test_without_a_counter_store_reads_below_half_of_the_limits_are_sampled(): void
    {
        $this->limits = new ReadLimits(300, 6000);
        $rates = [];
        $limiter = $this->sampled($rates);

        for ($i = 1; $i <= 100; ++$i) {
            $this->assertNull($limiter->admit(self::IP), 'Read ' . $i);
        }

        $minute = intdiv(self::START, 1000);
        $this->assertSame(array_fill(0, 10, ['read:cb007107', $minute]), $this->rows->writes, 'One write in ten.');
        $this->assertSame(['read:cb007107@' . $minute => 100], $this->rows->rows, 'Each write adds the rate.');
        $this->assertSame(100 + 10, $this->rows->statements, 'One read per request, one write in ten.');
        $this->assertSame(array_fill(0, 100, ReadLimiter::SAMPLE_RATE), $rates, 'One draw per admitted read.');
    }

    public function test_from_half_of_a_limit_every_read_is_written_and_the_limit_is_exact(): void
    {
        $this->limits = new ReadLimits(300, 6000);
        $limiter = $this->sampled();

        for ($i = 1; $i <= 150; ++$i) {
            $this->assertNull($limiter->admit(self::IP), 'Read ' . $i);
        }
        $this->assertSame(15, $this->takeWrites(), 'Below half (150): one write per ten reads.');

        for ($i = 151; $i <= 300; ++$i) {
            $this->assertNull($limiter->admit(self::IP), 'Read ' . $i);
        }
        $this->assertSame(150, $this->takeWrites(), 'From half on: one write per read.');

        $this->assertRefused($limiter->admit(self::IP), 300, 60, 'The 301st read is refused.');
        $this->assertSame(0, $this->takeWrites(), 'A refused read writes nothing.');
        $this->assertSame(['read:cb007107@' . intdiv(self::START, 1000) => 300], $this->rows->rows);
        $this->assertSame(301 + 15 + 150, $this->rows->statements);
    }

    public function test_a_sampled_step_never_crosses_half_and_the_count_never_passes_the_limit(): void
    {
        // The worst draws: every sampled read writes, so each counts as ten until the next step would pass half.
        remove_all_filters(ReadLimiter::SAMPLE_FILTER);
        $this->limits = new ReadLimits(300, 0);
        $limiter = $this->limiter(new InMemoryPersistentCache($this->clock, false), null, static fn (): int => 1);
        $minute = intdiv(self::START, 1000);

        for ($i = 1; $i <= 15; ++$i) {
            $this->assertNull($limiter->admit(self::IP));
        }
        $this->assertSame(['read:cb007107@' . $minute => 150], $this->rows->rows, 'Steps of ten up to half.');
        for ($i = 16; $i <= 165; ++$i) {
            $this->assertNull($limiter->admit(self::IP), 'Read ' . $i);
        }
        $this->assertRefused($limiter->admit(self::IP), 300, 60);
        $this->assertSame(['read:cb007107@' . $minute => 300], $this->rows->rows, 'Never above the limit.');
    }

    public function test_the_hour_limit_alone_is_sampled_up_to_its_half(): void
    {
        $this->limits = new ReadLimits(0, 100);
        $limiter = $this->sampled();

        for ($i = 1; $i <= 50; ++$i) {
            $this->assertNull($limiter->admit(self::IP), 'Read ' . $i);
            $this->clock->advance(1000);
        }
        $this->assertSame(5, $this->takeWrites(), 'Below half of the hour limit: one write per ten reads.');
        for ($i = 51; $i <= 100; ++$i) {
            $this->assertNull($limiter->admit(self::IP), 'Read ' . $i);
            $this->clock->advance(1000);
        }
        $this->assertSame(50, $this->takeWrites());
        $this->assertRefused($limiter->admit(self::IP), 100, 3600 - 100);
    }

    public function test_limits_too_small_for_a_sampled_step_count_every_read(): void
    {
        // A step of ten would pass half of 18 from the first read: counted exactly, as without sampling.
        $this->limits = new ReadLimits(18, 0);
        $rates = [];
        $limiter = $this->sampled($rates);

        for ($i = 1; $i <= 18; ++$i) {
            $this->assertNull($limiter->admit(self::IP));
        }
        $this->assertRefused($limiter->admit(self::IP), 18, 60);
        $this->assertSame(18, $this->takeWrites());
        $this->assertSame([], $rates, 'Nothing drawn.');
    }

    public function test_the_sample_rate_and_its_filter(): void
    {
        remove_all_filters(ReadLimiter::SAMPLE_FILTER);
        $this->assertSame(10, ReadLimiter::sampleRate());

        $cases = [[1, 1], [0, 1], [-5, 1], [25, 25], [100, 100], [500, 100], ['5', 10], [null, 10]];
        foreach ($cases as [$filtered, $expected]) {
            remove_all_filters(ReadLimiter::SAMPLE_FILTER);
            add_filter(ReadLimiter::SAMPLE_FILTER, static fn (): mixed => $filtered);
            $this->assertSame($expected, ReadLimiter::sampleRate(), var_export($filtered, true));
        }

        // Rate 1 counts every read, with no draw.
        add_filter(ReadLimiter::SAMPLE_FILTER, static fn (): int => 1, 20);
        $this->limits = new ReadLimits(300, 6000);
        $drawn = false;
        $limiter = $this->limiter(
            new InMemoryPersistentCache($this->clock, false),
            null,
            static function () use (&$drawn): int {
                $drawn = true;

                return 1;
            }
        );
        for ($i = 0; $i < 30; ++$i) {
            $limiter->admit(self::IP);
        }
        $this->assertSame(30, $this->takeWrites());
        $this->assertFalse($drawn);
    }

    public function test_the_mode_of_a_site(): void
    {
        $counters = new InMemoryCounters($this->clock);
        $off = new InMemoryPersistentCache($this->clock, false);

        $this->assertSame(ReadLimiter::MODE_DATABASE, ReadLimiter::modeFor($off, null));
        $this->assertSame(ReadLimiter::MODE_APCU, ReadLimiter::modeFor($off, $counters));
        $persistent = new InMemoryPersistentCache($this->clock);
        $this->assertSame(ReadLimiter::MODE_OBJECT_CACHE, ReadLimiter::modeFor($persistent, $counters));
    }

    public function test_read_buckets(): void
    {
        $this->assertSame('read:cb007107', ReadBucket::of(self::IP));
        $this->assertSame('read:20010db800000000', ReadBucket::of('2001:db8::1'));
        $this->assertSame('read:20010db800000000', ReadBucket::of('2001:db8::ffff:1:2:3'), 'One bucket per /64.');
        $this->assertSame('read:20010db800000001', ReadBucket::of('2001:db8:0:1::1'));
        $this->assertSame('read:cb007107', ReadBucket::of('::ffff:' . self::IP));
        $this->assertSame(self::IP, ReadBucket::address('read:cb007107'));
        $this->assertSame('2001:db8::/64', ReadBucket::address('read:20010db800000000'));
        $this->assertSame('2001:db8:0:1::/64', ReadBucket::address('read:20010db800000001'));
        $before = 'read:20010db8000000000000000000000001';
        $this->assertSame('2001:db8::1', ReadBucket::address($before), 'A bucket written before the /64 rule.');
        $this->assertNull(ReadBucket::of(''));
        $this->assertNull(ReadBucket::address(hash('sha256', 'global' . "\n" . 'ip:' . self::IP)));
        $this->assertNull(ReadBucket::address('read:cb0071'));
        $this->assertLessThanOrEqual(64, strlen((string) ReadBucket::of('ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff')));
    }

    /**
     * @param (Closure(int): int)|null $draw The sampling's draws; random_int() when null.
     */
    private function limiter(ObjectCache $cache, ?CounterStore $apcu, ?Closure $draw = null): ReadLimiter
    {
        return new ReadLimiter($cache, $apcu, $this->rows, fn (): ReadLimits => $this->limits, $this->clock, $draw);
    }

    /**
     * A database-mode limiter whose draws come in turn: the last of every `rate` draws is 1, so the sampled reads
     * that write are the 10th, 20th … and the count is exact at every multiple of the rate.
     *
     * @param list<int> $rates Receives the rate of each draw.
     */
    private function sampled(array &$rates = []): ReadLimiter
    {
        remove_all_filters(ReadLimiter::SAMPLE_FILTER);
        $draws = 0;

        return $this->limiter(
            new InMemoryPersistentCache($this->clock, false),
            null,
            static function (int $rate) use (&$draws, &$rates): int {
                $rates[] = $rate;

                return 0 === ++$draws % $rate ? 1 : 2;
            }
        );
    }

    /**
     * The writes so far, and forgets them.
     */
    private function takeWrites(): int
    {
        $count = count($this->rows->writes);
        $this->rows->writes = [];

        return $count;
    }

    private function assertRefused(?RawResponse $answer, int $limit, int $retryAfter, string $message = ''): void
    {
        $this->assertNotNull($answer, $message);
        $this->assertSame(429, $answer->get_status(), $message);
        $this->assertSame(ReadLimiter::MESSAGE, $answer->body(), $message);
        $this->assertSame([
            'RateLimit-Limit' => (string) $limit,
            'RateLimit-Remaining' => '0',
            'RateLimit-Reset' => (string) $retryAfter,
            'Retry-After' => (string) $retryAfter,
        ], array_intersect_key($answer->get_headers(), array_flip([
            'RateLimit-Limit',
            'RateLimit-Remaining',
            'RateLimit-Reset',
            'Retry-After',
        ])), $message);
    }
}
