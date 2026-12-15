<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\RateLimit;

/**
 * Per-address counts of comment list reads, one row per address and minute in the rate events table (decision D140).
 */
interface ReadCounts
{
    /**
     * The reads counted for the bucket in the minute that starts at `$minute` and in the rows from `$hour` on, in
     * one statement.
     *
     * @param int $minute Start of the minute, epoch seconds.
     * @param int $hour   Start of the hour, epoch seconds.
     * @return array{int, int} The minute's count and the hour's.
     */
    public function counts(string $bucket, int $minute, int $hour): array;

    /**
     * Adds reads to the bucket's row of the minute: one upsert on the primary key. More than one when a sampled write
     * stands for the reads it was drawn for (ReadLimiter::sampleRate()).
     *
     * @param int $minute Start of the minute, epoch seconds.
     * @param int $count  Reads to add, at least 1.
     */
    public function add(string $bucket, int $minute, int $count = 1): void;

    /**
     * Raises the bucket's row of the minute to a count kept elsewhere (an object cache or APCu): one upsert on the
     * primary key that never lowers the stored count.
     *
     * @param int $minute Start of the minute, epoch seconds.
     */
    public function record(string $bucket, int $minute, int $count): void;
}
