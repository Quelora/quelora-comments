<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Extensions\Gamification;

use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Extensions\Gamification\Engine\SiteCalendar;

/**
 * Site days and months (specs/gamification.md §3.1, decision D115): the members' midnight, not UTC's, including the
 * days the clocks change.
 */
final class SiteCalendarTest extends TestCase
{
    public function testDaysAndMonthsFollowTheSiteTimezone(): void
    {
        $calendar = new SiteCalendar(new DateTimeZone('America/Argentina/Buenos_Aires'));

        // 02:30 UTC on the 1st is still the evening of the 31st in Buenos Aires (UTC-3).
        $this->assertSame('2026-12-31', $calendar->day('2027-01-01 02:30:00.000'));
        $this->assertSame('2026-12', $calendar->month('2027-01-01 02:30:00.000'));
        $this->assertSame('2027-01-01', $calendar->day('2027-01-01 03:00:00.000'));
        $this->assertSame(['2027-01-01 03:00:00.000', '2027-01-02 03:00:00.000'], $calendar->bounds('2027-01-01'));
        $this->assertSame('2026-12-31', $calendar->previousDay('2027-01-01'));
        $this->assertSame('2028-02-28', $calendar->previousDay('2028-02-29'));
    }

    public function testADayWithAClockChangeIs23Or25HoursLong(): void
    {
        $calendar = new SiteCalendar(new DateTimeZone('Europe/Madrid'));

        $this->assertSame(['2026-03-28 23:00:00.000', '2026-03-29 22:00:00.000'], $calendar->bounds('2026-03-29'));
        $this->assertSame(['2026-10-24 22:00:00.000', '2026-10-25 23:00:00.000'], $calendar->bounds('2026-10-25'));
    }

    public function testWeeksAreIsoWeeksOfTheSiteDayNotPadded(): void
    {
        $calendar = new SiteCalendar(new DateTimeZone('America/Argentina/Buenos_Aires'));

        // Sunday evening in Buenos Aires is Monday in UTC: the site's week decides (the cloud mixed both, G12).
        $this->assertSame('2026-W5', $calendar->week('2026-02-02 02:00:00.000'));
        $this->assertSame('2026-W6', $calendar->week('2026-02-02 03:00:00.000'));
        // ISO years: 1 January 2027 is a Friday of the last week of 2026; 31 December 2024 is in week 1 of 2025.
        $this->assertSame('2026-W53', $calendar->week('2027-01-01 12:00:00.000'));
        $this->assertSame('2025-W1', $calendar->week('2024-12-31 12:00:00.000'));
    }

    public function testUtcSitesUseUtcDays(): void
    {
        $calendar = new SiteCalendar(new DateTimeZone('UTC'));

        $this->assertSame('2026-12-09', $calendar->day('2026-12-09 23:59:59.999'));
        $this->assertSame(['2026-12-09 00:00:00.000', '2026-12-10 00:00:00.000'], $calendar->bounds('2026-12-09'));
    }
}
