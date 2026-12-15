<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database;

use InvalidArgumentException;

/**
 * Converts between epoch milliseconds and the `datetime(3)` text the tables store (UTC, `Y-m-d H:i:s.vvv`).
 */
final class SqlDateTime
{
    private const PATTERN = '/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?$/D';

    /**
     * The `datetime(3)` value of an instant given in epoch milliseconds.
     */
    public static function fromMilliseconds(int $milliseconds): string
    {
        // intdiv() and % round toward zero; floor division keeps pre-1970 instants (imported data) correct.
        $seconds = (int) floor($milliseconds / 1000);
        $fraction = $milliseconds - $seconds * 1000;

        return gmdate('Y-m-d H:i:s', $seconds) . sprintf('.%03d', $fraction);
    }

    /**
     * Epoch milliseconds of a stored `datetime(3)` value (digits beyond milliseconds are dropped).
     *
     * @throws InvalidArgumentException When the value is not a MySQL datetime.
     */
    public static function toMilliseconds(string $value): int
    {
        if (1 !== preg_match(self::PATTERN, $value, $parts)) {
            throw new InvalidArgumentException('Not a datetime value.');
        }
        $seconds = strtotime($parts[1] . ' UTC');
        if (false === $seconds) {
            throw new InvalidArgumentException('Not a datetime value.');
        }
        $fraction = isset($parts[2]) ? (int) substr(str_pad($parts[2], 3, '0'), 0, 3) : 0;

        return $seconds * 1000 + $fraction;
    }
}
