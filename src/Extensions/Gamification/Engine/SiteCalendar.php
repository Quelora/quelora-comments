<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Engine;

use DateTimeImmutable;
use DateTimeZone;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;

/**
 * Days and months in the site's timezone (specs/gamification.md §3.1, decision D115): daily caps, streaks, daily
 * quests and the monthly points start at the members' midnight, not UTC's. Stored instants stay UTC `datetime(3)`.
 */
final class SiteCalendar
{
    /**
     * @param DateTimeZone $zone The site's timezone (wp_timezone()).
     */
    public function __construct(private DateTimeZone $zone)
    {
    }

    /**
     * The site's timezone.
     */
    public function zone(): DateTimeZone
    {
        return $this->zone;
    }

    /**
     * The site day (`YYYY-MM-DD`) of a stored instant.
     *
     * @param string $at `datetime(3)` UTC.
     */
    public function day(string $at): string
    {
        return $this->local($at)->format('Y-m-d');
    }

    /**
     * The site month (`YYYY-MM`) of a stored instant: the period of the monthly points.
     *
     * @param string $at `datetime(3)` UTC.
     */
    public function month(string $at): string
    {
        return $this->local($at)->format('Y-m');
    }

    /**
     * The ISO week (`YYYY-Wn`, the ISO year and the week number not padded, as the cloud writes it) of a stored
     * instant: the period of a weekly quest (§4.7).
     *
     * @param string $at `datetime(3)` UTC.
     */
    public function week(string $at): string
    {
        $local = $this->local($at);

        return sprintf('%s-W%d', $local->format('o'), (int) $local->format('W'));
    }

    /**
     * The day before a site day.
     *
     * @param string $day `YYYY-MM-DD`.
     */
    public function previousDay(string $day): string
    {
        return $this->midnight($day)->modify('-1 day')->format('Y-m-d');
    }

    /**
     * The day after a site day.
     *
     * @param string $day `YYYY-MM-DD`.
     */
    public function nextDay(string $day): string
    {
        return $this->midnight($day)->modify('+1 day')->format('Y-m-d');
    }

    /**
     * The instants a site day spans, `[start, end)` in stored form: a daily cap counts the ledger rows between them.
     * A day is 23 or 25 hours long when the clocks change.
     *
     * @param string $day `YYYY-MM-DD`.
     * @return array{string, string}
     */
    public function bounds(string $day): array
    {
        $start = $this->midnight($day);
        $end = $start->modify('+1 day');

        return [self::stored($start), self::stored($end)];
    }

    /**
     * The site's local time of a stored instant.
     */
    private function local(string $at): DateTimeImmutable
    {
        $milliseconds = SqlDateTime::toMilliseconds($at);

        return (new DateTimeImmutable('@' . (int) floor($milliseconds / 1000)))->setTimezone($this->zone);
    }

    /**
     * The site's midnight that starts a day.
     */
    private function midnight(string $day): DateTimeImmutable
    {
        $midnight = DateTimeImmutable::createFromFormat('!Y-m-d', $day, $this->zone);

        return false === $midnight ? new DateTimeImmutable('@0') : $midnight;
    }

    /**
     * An instant in stored form (UTC, milliseconds).
     */
    private static function stored(DateTimeImmutable $instant): string
    {
        return SqlDateTime::fromMilliseconds($instant->getTimestamp() * 1000);
    }
}
