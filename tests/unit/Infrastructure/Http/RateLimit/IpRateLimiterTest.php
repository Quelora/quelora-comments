<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Http\RateLimit;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Http\RateLimit\IpRateLimiter;
use Quelora\Comments\Infrastructure\Http\RateLimit\Limiter;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryPersistentCache;

/**
 * Covers the per-address counters in a persistent object cache: the original windows and maximums, fixed windows,
 * and one counter per limiter and address.
 */
final class IpRateLimiterTest extends TestCase
{
    /**
     * Start of a 60 s window (and so of a 2 s one).
     */
    private const START = 1796428800000;

    private FixedClock $clock;

    private InMemoryPersistentCache $cache;

    private IpRateLimiter $limiter;

    protected function setUp(): void
    {
        $this->clock = new FixedClock(self::START);
        $this->cache = new InMemoryPersistentCache($this->clock);
        $this->limiter = new IpRateLimiter($this->cache, $this->clock);
    }

    public function testTheOriginalLimiters(): void
    {
        $global = Limiter::named(Limiter::GLOBAL);
        $strict = Limiter::named(Limiter::STRICT);

        self::assertSame(
            [60, 600, 'Too many requests. Please try again later. [Global]'],
            [$global->window, $global->max, $global->message]
        );
        self::assertSame(
            [2, 10, 'Too many requests. Please slow down. [Strict]'],
            [$strict->window, $strict->max, $strict->message]
        );
    }

    public function testTheStrictLimiterAllowsTenRequestsPerTwoSeconds(): void
    {
        $strict = Limiter::named(Limiter::STRICT);
        for ($i = 1; $i <= 10; ++$i) {
            self::assertNull($this->limiter->hit($strict, '203.0.113.5'), 'Request ' . $i);
        }
        $this->clock->advance(500);

        self::assertSame(2, $this->limiter->hit($strict, '203.0.113.5'), 'Seconds until the window ends, rounded up.');
        self::assertNull($this->limiter->hit($strict, '203.0.113.6'), 'Each address has its own counter.');
        $this->clock->advance(1500);
        self::assertNull($this->limiter->hit($strict, '203.0.113.5'), 'A new window starts from zero.');
    }

    public function testTheGlobalLimiterAllowsSixHundredRequestsPerMinute(): void
    {
        $global = Limiter::named(Limiter::GLOBAL);
        for ($i = 1; $i <= 600; ++$i) {
            self::assertNull($this->limiter->hit($global, '2001:db8::1'));
        }
        $this->clock->advance(59000);

        self::assertSame(1, $this->limiter->hit($global, '2001:db8::1'));
        self::assertSame(1, $this->limiter->hit($global, '2001:db8::1'), 'Rejected requests count too.');
        $this->clock->advance(1000);
        self::assertNull($this->limiter->hit($global, '2001:db8::1'));
    }

    public function testLimitersCountSeparately(): void
    {
        for ($i = 1; $i <= 10; ++$i) {
            $this->limiter->hit(Limiter::named(Limiter::STRICT), '203.0.113.5');
        }

        self::assertNull($this->limiter->hit(Limiter::named(Limiter::GLOBAL), '203.0.113.5'));
        self::assertSame(1, $this->cache->count('rl:global:'));
        self::assertSame(1, $this->cache->count('rl:strict:'));
    }

    public function testCountersExpireWithTheirWindow(): void
    {
        $this->limiter->hit(Limiter::named(Limiter::STRICT), '203.0.113.5');
        $this->clock->advance(2000);

        self::assertSame(0, $this->cache->count('rl:'));
    }
}
