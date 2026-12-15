<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Jobs;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Jobs\Backoff;

/**
 * Covers the retry delays: one minute, doubling, capped at one hour.
 */
final class BackoffTest extends TestCase
{
    public function testDoublesFromOneMinuteUpToOneHour(): void
    {
        self::assertSame(60_000, Backoff::delayMs(1));
        self::assertSame(120_000, Backoff::delayMs(2));
        self::assertSame(240_000, Backoff::delayMs(3));
        self::assertSame(480_000, Backoff::delayMs(4));
        self::assertSame(1_920_000, Backoff::delayMs(6));
        self::assertSame(3_600_000, Backoff::delayMs(7));
        self::assertSame(3_600_000, Backoff::delayMs(PHP_INT_MAX));
        self::assertSame(60_000, Backoff::delayMs(0));
    }
}
