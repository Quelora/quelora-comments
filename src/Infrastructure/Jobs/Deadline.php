<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Jobs;

use Quelora\Comments\Infrastructure\Database\Clock;

/**
 * The end of a runner's time budget. Handlers that loop (purges, batches) check it between steps, so a run that
 * WP-Cron started on a visitor's request ends on time.
 */
final class Deadline
{
    /**
     * @param Clock $clock Time source.
     * @param int   $endMs Epoch milliseconds at which the budget is spent.
     */
    public function __construct(private Clock $clock, private int $endMs)
    {
    }

    /**
     * A deadline the given number of milliseconds from now.
     */
    public static function in(Clock $clock, int $milliseconds): self
    {
        return new self($clock, $clock->milliseconds() + $milliseconds);
    }

    /**
     * Whether the budget is spent.
     */
    public function passed(): bool
    {
        return $this->clock->milliseconds() >= $this->endMs;
    }
}
