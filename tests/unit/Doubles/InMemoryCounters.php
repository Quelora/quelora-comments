<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Http\RateLimit\CounterStore;

/**
 * Counters with lifetimes, standing for APCu (ApcuCounters), which the test processes do not enable.
 */
final class InMemoryCounters implements CounterStore
{
    /**
     * @var array<string, array{count: int, expires: int}> Expiry in epoch milliseconds.
     */
    public array $counters = [];

    public function __construct(private Clock $clock)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function increment(string $key, int $ttl): int
    {
        $now = $this->clock->milliseconds();
        if (!isset($this->counters[$key]) || $this->counters[$key]['expires'] <= $now) {
            $this->counters[$key] = ['count' => 0, 'expires' => $now + $ttl * 1000];
        }

        return ++$this->counters[$key]['count'];
    }
}
