<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Extensions\Gamification;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Extensions\Gamification\Engine\Streak;

/**
 * Streak counting (specs/gamification.md §4.8): consecutive activity days, a freeze bridging a gap, a restart.
 */
final class StreakTest extends TestCase
{
    public function testTheFirstActivityStartsAtOneAndTheNextDayContinues(): void
    {
        $first = (new Streak())->after('2026-12-09', '2026-12-08');
        $again = $first->after('2026-12-09', '2026-12-08');
        $next = $again->after('2026-12-10', '2026-12-09');

        $this->assertSame([1, 1, '2026-12-09'], [$first->current, $first->longest, $first->lastActionDate]);
        $this->assertFalse($again->differs($first), 'A second activity on the same day changes nothing.');
        $this->assertSame([2, 2, '2026-12-10'], [$next->current, $next->longest, $next->lastActionDate]);
        $this->assertFalse($next->freezeUsed);
    }

    public function testAGapRestartsUnlessAFreezeBridgesIt(): void
    {
        $streak = new Streak(5, 9, '2026-12-01', 0);
        $restarted = $streak->after('2026-12-09', '2026-12-08');
        $frozen = (new Streak(5, 5, '2026-12-01', 2))->after('2026-12-09', '2026-12-08');

        $this->assertSame([1, 9], [$restarted->current, $restarted->longest]);
        $this->assertSame([6, 6, 1], [$frozen->current, $frozen->longest, $frozen->freezes]);
        $this->assertTrue($frozen->freezeUsed);
    }

    public function testAFirstActivityEverSpendsNoFreezeAndAnOlderDayChangesNothing(): void
    {
        $first = (new Streak(0, 0, null, 1))->after('2026-12-09', '2026-12-08');
        $older = (new Streak(3, 3, '2026-12-09', 0))->after('2026-12-07', '2026-12-06');

        $this->assertSame([1, 1], [$first->current, $first->freezes]);
        $this->assertFalse($first->freezeUsed);
        $this->assertSame([3, '2026-12-09'], [$older->current, $older->lastActionDate]);
    }

    public function testAClaimRecordsItsDayAndAWeeklyOneRestartsTheCount(): void
    {
        $streak = new Streak(4, 6, '2026-12-09', 1, false, '2026-12-08');
        $daily = $streak->claimed('2026-12-09', false);
        $weekly = (new Streak(7, 7, '2026-12-09'))->claimed('2026-12-09', true);
        $next = $daily->after('2026-12-10', '2026-12-09');

        $this->assertSame([4, 6, '2026-12-09', 1, '2026-12-09'], [
            $daily->current,
            $daily->longest,
            $daily->lastActionDate,
            $daily->freezes,
            $daily->lastClaimDate,
        ]);
        $this->assertTrue($daily->differs($streak));
        $this->assertSame([0, 7], [$weekly->current, $weekly->longest]);
        $this->assertSame([5, '2026-12-09'], [$next->current, $next->lastClaimDate], 'Activities keep the claim day.');
    }
}
