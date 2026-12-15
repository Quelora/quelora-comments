<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Extensions\Gamification;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Extensions\Gamification\Claims\ClaimRefused;
use Quelora\Comments\Extensions\Gamification\Claims\StreakBonus;
use Quelora\Comments\Extensions\Gamification\Engine\Streak;

/**
 * When a streak can be claimed and what it pays (specs/gamification.md §4.8): with one date format the daily case
 * works, which it never did in the cloud (G1).
 */
final class StreakBonusTest extends TestCase
{
    private const TODAY = '2026-12-09';
    private const YESTERDAY = '2026-12-08';

    public function testAnActivityTodayOrAnUnclaimedOneYesterdayIsClaimable(): void
    {
        $bonus = new StreakBonus(true, 50, 2500);

        $this->assertTrue($bonus->claimable(new Streak(1, 1, self::TODAY), self::TODAY, self::YESTERDAY));
        $this->assertTrue($bonus->claimable(
            new Streak(2, 2, self::TODAY, 0, false, self::YESTERDAY),
            self::TODAY,
            self::YESTERDAY
        ));
        $this->assertTrue($bonus->claimable(
            new Streak(2, 2, self::YESTERDAY, 0, false, '2026-12-07'),
            self::TODAY,
            self::YESTERDAY
        ));
        $this->assertTrue($bonus->claimable(new Streak(2, 2, self::YESTERDAY), self::TODAY, self::YESTERDAY));
    }

    public function testRefusalsSayWhy(): void
    {
        $this->assertSame(
            ClaimRefused::STREAK_CLAIMED,
            self::refusal(new Streak(1, 1, self::TODAY, 0, false, self::TODAY))
        );
        $this->assertSame(
            ClaimRefused::NO_STREAK,
            self::refusal(new Streak(2, 2, self::YESTERDAY, 0, false, self::YESTERDAY))
        );
        $this->assertSame(ClaimRefused::NO_STREAK, self::refusal(new Streak(3, 3, '2026-12-01')));
        $this->assertSame(ClaimRefused::NO_STREAK, self::refusal(new Streak()));
    }

    public function testAWeekOrMorePaysMoreWhateverTheLastActivity(): void
    {
        $bonus = new StreakBonus(true, 50, 2500);
        $week = new Streak(7, 7, '2026-12-01', 0, false, self::YESTERDAY);

        $this->assertNull(self::refusal($week));
        $this->assertSame([250, 5000], [$bonus->coinsFor($week), $bonus->xpFor($week)]);
        $this->assertSame([50, 2500], [$bonus->coinsFor(new Streak(6)), $bonus->xpFor(new Streak(6))]);
        $this->assertSame(
            ClaimRefused::STREAK_CLAIMED,
            self::refusal(new Streak(9, 9, self::TODAY, 0, false, self::TODAY))
        );
    }

    public function testAnInactiveRuleClosesClaims(): void
    {
        $bonus = new StreakBonus(false, 50, 2500);

        $this->assertFalse($bonus->claimable(new Streak(1, 1, self::TODAY), self::TODAY, self::YESTERDAY));
    }

    /**
     * The refusal's text today, or null.
     */
    private static function refusal(Streak $streak): ?string
    {
        return StreakBonus::refusal($streak, self::TODAY, self::YESTERDAY)?->getMessage();
    }
}
