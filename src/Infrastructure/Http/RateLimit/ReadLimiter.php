<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\RateLimit;

use Closure;
use Quelora\Comments\Infrastructure\Cache\ObjectCache;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Http\ErrorResponse;
use Quelora\Comments\Infrastructure\Http\RawResponse;

/**
 * The read limits (decision D140): how many comment list reads (Route::$readLimited: threads, replies, nested trees)
 * one address may make without a member token, per fixed minute and per fixed hour (ReadLimits). Members and
 * administrators are not counted here: they keep the limits of D70 and D88. Above a limit the answer is 429 with the
 * rate limiters' plain-text body and headers, `Retry-After` included.
 *
 * Where the counts live, in this order:
 *
 * - a persistent object cache, then APCu: two counters per address (the minute's and the hour's), no database
 *   statement; every read counts, the refused ones too. So that the reads per address can still be listed
 *   (ReadCounts, for a future "top readers" view), the minute's count is written to the rate events table each time
 *   it reaches a multiple of CHART_STEP: an address that reads less than that in a minute costs no write, and the
 *   listed count is the real one rounded down to the step;
 * - otherwise the rate events table: one statement reads the address's minute and hour, then, if the read is
 *   admitted, one upsert adds to the address's row of the minute (the primary key: one row per address and
 *   minute). A refused read writes nothing, so a flood past the limit costs one indexed read per request. While the
 *   address is below half of its limits, reads are sampled: one in sampleRate() (SAMPLE_RATE by default), drawn at
 *   random, writes and adds the rate, so the expected count stays exact and an ordinary reader costs about 0.1
 *   writes per read; from half of a limit on, with no room left for a sampled step below that half, every admitted
 *   read is written, so the last half of a limit is counted read by read. The sampled half is an estimate (a
 *   standard deviation of about sqrt(9n) reads after n sampled reads) that carries into the total; a rate of 1
 *   counts every read.
 */
final class ReadLimiter
{
    /** Counted in the persistent object cache. */
    public const MODE_OBJECT_CACHE = 'object-cache';

    /** Counted in APCu. */
    public const MODE_APCU = 'apcu';

    /** Counted in the rate events table. */
    public const MODE_DATABASE = 'database';

    /** With a cache counting, the minute's count is written to the table at each multiple of this. */
    public const CHART_STEP = 10;

    /** Without a counter store, one read in this many is written while an address is below half of its limits. */
    public const SAMPLE_RATE = 10;

    /** The largest sample rate the filter may set. */
    public const MAX_SAMPLE_RATE = 100;

    /** Filters the sample rate (1 to MAX_SAMPLE_RATE; 1 counts every read). */
    public const SAMPLE_FILTER = 'quelora_comments_read_count_sample';

    /** The 429 body, in the style of the original's limiters (Limiter). */
    public const MESSAGE = 'Too many requests. Please try again later. [Read]';

    /** @var Closure(): ReadLimits */
    private Closure $limits;

    /** @var Closure(int): int */
    private Closure $draw;

    /**
     * @param ObjectCache               $cache  Counts when it is persistent.
     * @param CounterStore|null         $apcu   APCu's counters when APCu is available (ApcuCounters::available()).
     * @param ReadCounts                $rows   The rate events table.
     * @param Closure(): ReadLimits     $limits The site's limits, read when a request is checked.
     * @param Clock                     $clock  Decides the windows.
     * @param (Closure(int): int)|null  $draw   Draws a whole number from 1 to the given rate; a sampled read writes
     *                                          on 1. random_int() when null.
     */
    public function __construct(
        private ObjectCache $cache,
        private ?CounterStore $apcu,
        private ReadCounts $rows,
        Closure $limits,
        private Clock $clock,
        ?Closure $draw = null
    ) {
        $this->limits = $limits;
        $this->draw = $draw ?? static fn (int $rate): int => random_int(1, $rate);
    }

    /**
     * Where the counts live on this site: one of the MODE_ constants.
     */
    public function mode(): string
    {
        return self::modeFor($this->cache, $this->apcu);
    }

    /**
     * Where the counts live with this object cache and these APCu counters (null without APCu).
     */
    public static function modeFor(ObjectCache $cache, ?CounterStore $apcu): string
    {
        if ($cache->isPersistent()) {
            return self::MODE_OBJECT_CACHE;
        }

        return null === $apcu ? self::MODE_DATABASE : self::MODE_APCU;
    }

    /**
     * Counts an anonymous comment list read from the address; returns the 429 answer when a limit is reached, null
     * when the read may proceed. Nothing is counted while both limits are off or without a valid address.
     */
    public function admit(string $address): ?RawResponse
    {
        $limits = ($this->limits)();
        $bucket = ReadBucket::of($address);
        if ($limits->off() || null === $bucket) {
            return null;
        }
        $now = $this->clock->milliseconds();
        $minute = intdiv($now, 60000) * 60;
        $hour = intdiv($now, 3600000) * 3600;
        $mode = $this->mode();
        if (self::MODE_DATABASE === $mode) {
            [$minuteCount, $hourCount] = $this->rows->counts($bucket, $minute, $hour);
            $refused = $this->refusal($limits, $minuteCount, $hourCount, $minute, $hour, $now);
            if (null === $refused) {
                $this->count($bucket, $minute, $limits, $minuteCount, $hourCount);
            }

            return $refused;
        }
        $counters = self::MODE_APCU === $mode && null !== $this->apcu
            ? $this->apcu
            : new ObjectCacheCounters($this->cache);
        $key = substr($bucket, strlen(ReadBucket::PREFIX));
        $minuteCount = $counters->increment('rl:read-m:' . $key . ':' . $minute, 120);
        $hourCount = $counters->increment('rl:read-h:' . $key . ':' . $hour, 3660);
        if (0 === $minuteCount % self::CHART_STEP) {
            $this->rows->record($bucket, $minute, $minuteCount);
        }

        // The counters include this read: the limit is reached when the reads before it fill it.
        return $this->refusal($limits, $minuteCount - 1, $hourCount - 1, $minute, $hour, $now);
    }

    /**
     * How many reads one sampled write stands for: the filter's value from 1 to MAX_SAMPLE_RATE, else SAMPLE_RATE.
     */
    public static function sampleRate(): int
    {
        $rate = self::filteredSampleRate();
        if (!is_int($rate)) {
            return self::SAMPLE_RATE;
        }

        return max(1, min(self::MAX_SAMPLE_RATE, $rate));
    }

    /**
     * Writes an admitted read to the table: sampled while a sampled step keeps the address within half of every limit
     * that is on, else exactly.
     */
    private function count(string $bucket, int $minute, ReadLimits $limits, int $minuteCount, int $hourCount): void
    {
        $rate = self::sampleRate();
        $sampled = $rate > 1
            && self::belowHalf($limits->perMinute, $minuteCount + $rate)
            && self::belowHalf($limits->perHour, $hourCount + $rate);
        if ($sampled) {
            if (1 === ($this->draw)($rate)) {
                $this->rows->add($bucket, $minute, $rate);
            }

            return;
        }
        $this->rows->add($bucket, $minute);
    }

    /**
     * Whether a count stays within half of a limit; a limit that is off (0) never stops sampling.
     */
    private static function belowHalf(int $limit, int $count): bool
    {
        return 0 === $limit || 2 * $count <= $limit;
    }

    /**
     * The filter's value, which may be anything a callback returns.
     */
    private static function filteredSampleRate(): mixed
    {
        /**
         * Filters how many comment list reads one sampled write stands for when the read limits count in the
         * database (no persistent object cache, no APCu), while an address is below half of its limits.
         *
         * @param int $rate Default 10; 1 to 100, 1 writes every admitted read.
         */
        return apply_filters(self::SAMPLE_FILTER, self::SAMPLE_RATE);
    }

    /**
     * The 429 answer when the reads already counted fill a limit, else null.
     *
     * @param int $now Epoch milliseconds.
     */
    private function refusal(
        ReadLimits $limits,
        int $minuteCount,
        int $hourCount,
        int $minute,
        int $hour,
        int $now
    ): ?RawResponse {
        if ($limits->perMinute > 0 && $minuteCount >= $limits->perMinute) {
            return self::rejection($limits->perMinute, ($minute + 60) * 1000 - $now);
        }
        if ($limits->perHour > 0 && $hourCount >= $limits->perHour) {
            return self::rejection($limits->perHour, ($hour + 3600) * 1000 - $now);
        }

        return null;
    }

    /**
     * The answer of a reached limit, with the rate limiters' headers.
     *
     * @param int $limit     The limit reached.
     * @param int $remaining Milliseconds until its window ends.
     */
    private static function rejection(int $limit, int $remaining): RawResponse
    {
        $retryAfter = (string) max(1, (int) ceil($remaining / 1000));

        return ErrorResponse::text(429, self::MESSAGE, [
            'RateLimit-Limit' => (string) $limit,
            'RateLimit-Remaining' => '0',
            'RateLimit-Reset' => $retryAfter,
            'Retry-After' => $retryAfter,
        ]);
    }
}
