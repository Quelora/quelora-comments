<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Infrastructure\Database\Clock;

/**
 * A clock that only moves when the test moves it.
 */
final class FixedClock implements Clock
{
    /**
     * @param int $now Epoch milliseconds returned until changed.
     */
    public function __construct(public int $now)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function milliseconds(): int
    {
        return $this->now;
    }

    /**
     * Moves the clock forward.
     */
    public function advance(int $milliseconds): void
    {
        $this->now += $milliseconds;
    }
}
