<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Usage;

use InvalidArgumentException;

/**
 * What one request adds to one metric's row of the current hour (`quelora_usage`, specs/usage-capacity.md §3): the
 * counters are added, the peak is kept when it is higher. Never an IP address or a member id: a metric name is one of
 * UsageMetric's, and every value is a number.
 */
final class UsageDelta
{
    /**
     * @param string $metric  The metric (UsageMetric).
     * @param int    $events  Events, estimated (a sampled request counts for the sampling rate).
     * @param int    $samples Observations measured.
     * @param int    $timeUs  Their time, summed, in microseconds.
     * @param int    $queries Their database queries, summed.
     * @param int    $units   Units, summed (characters sent to a translation provider, seconds, jobs).
     * @param int    $peak    The highest value observed (peak memory in KiB, seconds, jobs).
     * @throws InvalidArgumentException When the metric name is not valid or a value is negative.
     */
    public function __construct(
        public string $metric,
        public int $events = 0,
        public int $samples = 0,
        public int $timeUs = 0,
        public int $queries = 0,
        public int $units = 0,
        public int $peak = 0
    ) {
        if (!UsageMetric::valid($metric)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A programming error, never output.
            throw new InvalidArgumentException(sprintf('Invalid usage metric "%s".', $metric));
        }
        if (min($events, $samples, $timeUs, $queries, $units, $peak) < 0) {
            throw new InvalidArgumentException('Usage values are never negative.');
        }
    }

    /**
     * This delta with another one of the same metric added.
     */
    public function plus(self $other): self
    {
        return new self(
            $this->metric,
            $this->events + $other->events,
            $this->samples + $other->samples,
            $this->timeUs + $other->timeUs,
            $this->queries + $other->queries,
            $this->units + $other->units,
            max($this->peak, $other->peak)
        );
    }
}
