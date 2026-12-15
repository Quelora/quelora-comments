<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Text\JsDate;

/**
 * Dates as the original serialized them: JavaScript's `Date.prototype.toJSON()`, ISO 8601 in UTC with milliseconds
 * (`2026-12-05T14:02:08.512Z`, specs/public-api.md §2.9).
 */
final class ApiDate
{
    /**
     * The JSON date of an instant in epoch milliseconds.
     */
    public static function fromMilliseconds(int $milliseconds): string
    {
        // Floor division keeps instants before 1970 (imported data) correct, as in SqlDateTime.
        $seconds = (int) floor($milliseconds / 1000);

        return gmdate('Y-m-d\TH:i:s', $seconds) . sprintf('.%03dZ', $milliseconds - $seconds * 1000);
    }

    /**
     * The JSON date of a stored `datetime(3)` value.
     *
     * @throws \InvalidArgumentException When the value is not a MySQL datetime.
     */
    public static function fromSql(string $value): string
    {
        return self::fromMilliseconds(SqlDateTime::toMilliseconds($value));
    }

    /**
     * The stored `datetime(3)` of a date query parameter (`dateFrom`, `dateTo`) as the original's `new Date(value)`
     * read it, or null when it is absent or not a date.
     */
    public static function toSql(mixed $value): ?string
    {
        if (!is_string($value) || '' === $value || !JsDate::parses($value)) {
            return null;
        }
        try {
            $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (Exception) {
            return null;
        }

        return SqlDateTime::fromMilliseconds(
            $date->getTimestamp() * 1000 + intdiv((int) $date->format('u'), 1000)
        );
    }
}
