<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Stats;

use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Http\ApiDate;

/**
 * The date range of a statistics request (specs/admin-api.md §3.4, the original's `getValidDateRange`):
 *
 * - `dateTo` is the query's, or now when it is absent or not a date;
 * - when `dateFrom` is absent, not a date or later than `dateTo`, the range becomes the last seven days up to now;
 * - otherwise a range shorter than 24 hours is widened to the 24 hours before `dateTo`.
 *
 * Local rule: a range longer than MAX_DAYS is shortened to the MAX_DAYS before `dateTo`, so the hourly series and
 * the token usage the statistics read stay bounded. The effective range is echoed as `dateRange`, so the screen can
 * tell (the original had no bound).
 *
 * @immutable
 */
final class StatsRange
{
    public const DAY_MS = 86_400_000;

    /** Default span when no valid start is given (the original's `now - 7 days`). */
    public const DEFAULT_DAYS = 7;

    /** Longest span answered: one year and a day, so any calendar year fits. */
    public const MAX_DAYS = 366;

    /**
     * @param int $from Start, epoch milliseconds (inclusive).
     * @param int $to   End, epoch milliseconds (inclusive).
     */
    private function __construct(public int $from, public int $to)
    {
    }

    /**
     * The range of a request's `dateFrom` and `dateTo`.
     *
     * @param mixed $dateFrom The query's `dateFrom`.
     * @param mixed $dateTo   The query's `dateTo`.
     * @param int   $now      The current time, epoch milliseconds.
     */
    public static function of(mixed $dateFrom, mixed $dateTo, int $now): self
    {
        $to = self::milliseconds($dateTo) ?? $now;
        $from = self::milliseconds($dateFrom);
        if (null === $from || $from > $to) {
            return new self($now - self::DEFAULT_DAYS * self::DAY_MS, $now);
        }
        if ($to - $from < self::DAY_MS) {
            return new self($to - self::DAY_MS, $to);
        }
        if ($to - $from > self::MAX_DAYS * self::DAY_MS) {
            return new self($to - self::MAX_DAYS * self::DAY_MS, $to);
        }

        return new self($from, $to);
    }

    /**
     * The start as a stored `datetime(3)`.
     */
    public function fromSql(): string
    {
        return SqlDateTime::fromMilliseconds($this->from);
    }

    /**
     * The end as a stored `datetime(3)`.
     */
    public function toSql(): string
    {
        return SqlDateTime::fromMilliseconds($this->to);
    }

    /**
     * The first UTC day of the range, `YYYY-MM-DD`.
     */
    public function firstDay(): string
    {
        return gmdate('Y-m-d', (int) floor($this->from / 1000));
    }

    /**
     * The last UTC day of the range, `YYYY-MM-DD`.
     */
    public function lastDay(): string
    {
        return gmdate('Y-m-d', (int) floor($this->to / 1000));
    }

    /**
     * The `dateRange` member of the responses: `{from, to}` as JSON dates.
     *
     * @return array{from: string, to: string}
     */
    public function toJson(): array
    {
        return ['from' => ApiDate::fromMilliseconds($this->from), 'to' => ApiDate::fromMilliseconds($this->to)];
    }

    /**
     * A query date in epoch milliseconds, or null when it is absent or not a date.
     */
    private static function milliseconds(mixed $value): ?int
    {
        $sql = ApiDate::toSql($value);

        return null === $sql ? null : SqlDateTime::toMilliseconds($sql);
    }
}
