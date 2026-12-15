<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Extensions\Gamification;

use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Extensions\Gamification\Engine\SiteCalendar;
use Quelora\Comments\Extensions\Gamification\Quests\Quest;

/**
 * Quest periods and dates (specs/gamification.md §4.7): the site day, the ISO week or one period for good; counted
 * only while active and within the dates (the cloud ignored them, G12).
 */
final class QuestTest extends TestCase
{
    private const AT = '2026-12-09 12:00:00.000';

    public function testThePeriodFollowsTheFrequency(): void
    {
        $calendar = new SiteCalendar(new DateTimeZone('UTC'));

        $this->assertSame('2026-12-09', self::quest(Quest::DAILY)->period($calendar, self::AT));
        $this->assertSame('2026-W50', self::quest(Quest::WEEKLY)->period($calendar, self::AT));
        $this->assertSame(Quest::LIFETIME, self::quest(Quest::ONETIME)->period($calendar, self::AT));
        $this->assertSame(Quest::LIFETIME, self::quest(Quest::INFINITE)->period($calendar, self::AT));
        $this->assertTrue(self::quest(Quest::INFINITE)->repeats());
        $this->assertFalse(self::quest(Quest::ONETIME)->repeats());
    }

    public function testItCountsItsActionWhileActiveAndWithinItsDates(): void
    {
        $this->assertTrue(self::quest(Quest::DAILY)->counts('COMMENT_CREATED', self::AT));
        $this->assertFalse(self::quest(Quest::DAILY)->counts('REPLY_CREATED', self::AT));
        $this->assertFalse(self::quest(Quest::DAILY, false)->counts('COMMENT_CREATED', self::AT));
        $this->assertTrue(self::quest(Quest::DAILY, true, self::AT, self::AT)->isOpenAt(self::AT));
        $this->assertFalse(self::quest(Quest::DAILY, true, '2026-12-09 12:00:00.001')->isOpenAt(self::AT));
        $this->assertFalse(self::quest(Quest::DAILY, true, null, '2026-12-09 11:59:59.999')->isOpenAt(self::AT));
    }

    public function testAPeriodIsCurrentWhileTheInstantFallsInIt(): void
    {
        $calendar = new SiteCalendar(new DateTimeZone('UTC'));

        $this->assertTrue(Quest::isCurrent('2026-12-09', $calendar, self::AT));
        $this->assertTrue(Quest::isCurrent('2026-W50', $calendar, self::AT));
        $this->assertTrue(Quest::isCurrent(Quest::LIFETIME, $calendar, self::AT));
        $this->assertFalse(Quest::isCurrent('2026-12-08', $calendar, self::AT));
        $this->assertFalse(Quest::isCurrent('2026-W49', $calendar, self::AT));
    }

    private static function quest(
        string $frequency,
        bool $active = true,
        ?string $start = null,
        ?string $end = null
    ): Quest {
        return new Quest(
            str_repeat('a', 24),
            'Comment twice',
            'star',
            $frequency,
            $active,
            $start,
            $end,
            'COMMENT_CREATED',
            2,
            30,
            10
        );
    }
}
