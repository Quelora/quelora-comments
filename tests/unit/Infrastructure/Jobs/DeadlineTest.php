<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Jobs;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;

/**
 * Covers the end of a time budget.
 */
final class DeadlineTest extends TestCase
{
    public function testPassesWhenTheBudgetIsSpent(): void
    {
        $clock = new FixedClock(1_000);
        $deadline = Deadline::in($clock, 20_000);

        $clock->advance(19_999);
        self::assertFalse($deadline->passed());

        $clock->advance(1);
        self::assertTrue($deadline->passed());
    }
}
