<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Infrastructure\Database\Lock;

/**
 * Lock held in memory; can simulate a lock taken by another process, before or during a run.
 */
final class InMemoryLock implements Lock
{
    /**
     * Whether some process holds the lock.
     */
    public bool $held = false;

    /**
     * Number of successful acquisitions.
     */
    public int $acquisitions = 0;

    /**
     * Number of successful renewals after which renew() reports the lock lost; null never loses it.
     */
    public ?int $loseAfterRenewals = null;

    /**
     * Number of successful renewals.
     */
    public int $renewals = 0;

    /**
     * {@inheritDoc}
     */
    public function acquire(): bool
    {
        if ($this->held) {
            return false;
        }
        $this->held = true;
        ++$this->acquisitions;

        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function renew(): bool
    {
        if (!$this->held || $this->renewals === $this->loseAfterRenewals) {
            return false;
        }
        ++$this->renewals;

        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function release(): void
    {
        $this->held = false;
    }
}
