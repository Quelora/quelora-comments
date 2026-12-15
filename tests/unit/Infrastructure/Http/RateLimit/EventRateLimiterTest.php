<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Http\RateLimit;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Http\RateLimit\EventRateLimiter;
use Quelora\Comments\Infrastructure\Http\RateLimit\Limiter;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryRateEvents;

/**
 * Covers the event counters of sites without a persistent object cache (decision D88): the original's maximums per
 * fixed window, one counter per limiter and actor, one statement to read and one to count.
 */
final class EventRateLimiterTest extends TestCase
{
    /**
     * Start of a 60 s window (and so of a 2 s one).
     */
    private const START = 1796428800000;

    private const ACTOR = 'ip:203.0.113.7';

    private FixedClock $clock;

    private InMemoryRateEvents $events;

    private EventRateLimiter $limiter;

    protected function setUp(): void
    {
        $this->clock = new FixedClock(self::START);
        $this->events = new InMemoryRateEvents();
        $this->limiter = new EventRateLimiter($this->events, $this->clock);
    }

    public function testTheStrictLimiterRefusesTheEleventhRequestOfItsWindow(): void
    {
        for ($i = 1; $i <= 10; ++$i) {
            self::assertNull($this->limiter->exceeded($this->limiters(), self::ACTOR), 'Request ' . $i);
            $this->limiter->record($this->limiters(), self::ACTOR);
        }

        self::assertSame(Limiter::STRICT, $this->limiter->exceeded($this->limiters(), self::ACTOR)?->name);
        self::assertNull($this->limiter->exceeded($this->limiters(), 'ip:203.0.113.8'), 'Another address.');
        $this->clock->advance(2000);
        self::assertNull($this->limiter->exceeded($this->limiters(), self::ACTOR), 'The next window.');
    }

    public function testTheGlobalLimiterCountsAMinute(): void
    {
        for ($i = 0; $i < 600; ++$i) {
            $this->limiter->record($this->limiters(), self::ACTOR);
            $this->clock->advance(99);
        }

        self::assertSame(Limiter::GLOBAL, $this->limiter->exceeded($this->limiters(), self::ACTOR)?->name);
        $this->clock->now = self::START + 60000;
        self::assertNull($this->limiter->exceeded($this->limiters(), self::ACTOR));
    }

    public function testOneStatementToReadAndOneToCount(): void
    {
        $this->limiter->exceeded($this->limiters(), self::ACTOR);
        $this->limiter->record($this->limiters(), self::ACTOR);

        self::assertSame(2, $this->events->statements);
        self::assertCount(2, $this->events->counts, 'One row per limiter.');
    }

    public function testARouteWithoutLimitersTouchesNothing(): void
    {
        self::assertNull($this->limiter->exceeded([], self::ACTOR));
        $this->limiter->record([], self::ACTOR);

        self::assertSame(0, $this->events->statements);
    }

    /**
     * @return list<Limiter>
     */
    private function limiters(): array
    {
        return [Limiter::named(Limiter::GLOBAL), Limiter::named(Limiter::STRICT)];
    }
}
