<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Usage;

use Closure;
use Quelora\Comments\Infrastructure\Database\DatabaseError;

/**
 * What a request measured, kept in memory by hour and metric and written once, at the end of the request
 * (`shutdown`), as one upsert per hour (UsageRepository::add()). A request that measured nothing writes nothing.
 */
final class UsageBuffer
{
    /** @var array<int, array<string, UsageDelta>> By hour start, then metric. */
    private array $hours = [];

    /** @var Closure(): int */
    private Closure $now;

    /**
     * @param Closure(): int $now The current Unix time.
     */
    public function __construct(Closure $now)
    {
        $this->now = $now;
    }

    /**
     * Adds a delta to the current hour.
     */
    public function add(UsageDelta $delta): void
    {
        $hour = intdiv(($this->now)(), 3600) * 3600;
        $current = $this->hours[$hour][$delta->metric] ?? null;
        $this->hours[$hour][$delta->metric] = null === $current ? $delta : $current->plus($delta);
    }

    /**
     * Whether nothing waits to be written.
     */
    public function isEmpty(): bool
    {
        return [] === $this->hours;
    }

    /**
     * The deltas waiting, by hour start.
     *
     * @return array<int, list<UsageDelta>>
     */
    public function pending(): array
    {
        return array_map(static fn (array $metrics): array => array_values($metrics), $this->hours);
    }

    /**
     * Writes what waits and empties the buffer, even when the write fails: a lost hour of counts is better than a
     * second attempt in the same failing request.
     *
     * @throws DatabaseError
     */
    public function flush(UsageRepository $repository): void
    {
        $hours = $this->pending();
        $this->hours = [];
        foreach ($hours as $hour => $deltas) {
            $repository->add($hour, $deltas);
        }
    }
}
