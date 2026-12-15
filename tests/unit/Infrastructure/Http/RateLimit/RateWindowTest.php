<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Http\RateLimit;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Http\RateLimit\Limiter;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateWindow;

/**
 * Covers the keys of the rate events table (decision D88): fixed windows like the object cache counters', and one
 * bucket per limiter and actor that names neither in clear.
 */
final class RateWindowTest extends TestCase
{
    /**
     * Start of a 60 s window (and so of a 2 s one), in epoch milliseconds.
     */
    private const START = 1796428800000;

    public function testWindowsAreFixedAndStartAtAMultipleOfTheirLength(): void
    {
        $strict = Limiter::named(Limiter::STRICT);
        $global = Limiter::named(Limiter::GLOBAL);

        self::assertSame(1796428800, RateWindow::current($strict, 'ip:203.0.113.7', self::START)->start);
        self::assertSame(1796428800, RateWindow::current($strict, 'ip:203.0.113.7', self::START + 1999)->start);
        self::assertSame(1796428802, RateWindow::current($strict, 'ip:203.0.113.7', self::START + 2000)->start);
        self::assertSame(1796428800, RateWindow::current($global, 'ip:203.0.113.7', self::START + 59999)->start);
        self::assertSame(1796428860, RateWindow::current($global, 'ip:203.0.113.7', self::START + 60000)->start);
    }

    public function testOneBucketPerLimiterAndActorWithNeitherInClear(): void
    {
        $strict = Limiter::named(Limiter::STRICT);
        $bucket = RateWindow::current($strict, 'ip:203.0.113.7', self::START)->bucket;

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $bucket);
        self::assertStringNotContainsString('203.0.113.7', $bucket);
        self::assertSame($bucket, RateWindow::current($strict, 'ip:203.0.113.7', self::START + 5000)->bucket);
        self::assertNotSame($bucket, RateWindow::current($strict, 'ip:203.0.113.8', self::START)->bucket);
        self::assertNotSame(
            $bucket,
            RateWindow::current(Limiter::named(Limiter::GLOBAL), 'ip:203.0.113.7', self::START)->bucket
        );
    }

    public function testTheLongestWindowIsTheGlobalLimiters(): void
    {
        self::assertSame(60, Limiter::longestWindow());
    }
}
