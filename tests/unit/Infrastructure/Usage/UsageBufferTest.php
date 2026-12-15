<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Usage;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Usage\UsageBuffer;
use Quelora\Comments\Infrastructure\Usage\UsageDelta;

/**
 * A request's measures are summed per hour and metric in memory, so the request writes one statement per hour it
 * spanned, whatever it measured.
 */
final class UsageBufferTest extends TestCase
{
    public function testDeltasAreSummedPerHourAndMetric(): void
    {
        $now = 7200 + 59;
        $buffer = new UsageBuffer(static function () use (&$now): int {
            return $now;
        });
        self::assertTrue($buffer->isEmpty());

        $buffer->add(new UsageDelta('spend.translation', events: 1, units: 120));
        $buffer->add(new UsageDelta('spend.translation', events: 1, units: 80));
        $buffer->add(new UsageDelta('rest.config.read', events: 10, samples: 1, timeUs: 500, peak: 4096));
        $now = 10800;
        $buffer->add(new UsageDelta('spend.translation', events: 1, units: 5));

        $pending = $buffer->pending();
        self::assertSame([7200, 10800], array_keys($pending));
        self::assertCount(2, $pending[7200]);
        self::assertSame('spend.translation', $pending[7200][0]->metric);
        self::assertSame([2, 200], [$pending[7200][0]->events, $pending[7200][0]->units]);
        self::assertSame([10, 4096], [$pending[7200][1]->events, $pending[7200][1]->peak]);
        self::assertSame(5, $pending[10800][0]->units);
        self::assertFalse($buffer->isEmpty());
    }
}
