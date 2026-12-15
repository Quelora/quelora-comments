<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository;

use UnexpectedValueException;

/**
 * Typed reads from a row returned by wpdb (ARRAY_A), where every value is a string or null.
 *
 * A missing column is a programming error (a SELECT that does not match the record), so it throws instead of
 * defaulting.
 */
final class Row
{
    /**
     * @param array<string, mixed> $row
     */
    public static function string(array $row, string $column): string
    {
        $value = self::value($row, $column);
        if (null === $value) {
            $message = sprintf('Column %s is NULL.', $column);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A programming error, never output.
            throw new UnexpectedValueException($message);
        }

        return (string) $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function nullableString(array $row, string $column): ?string
    {
        $value = self::value($row, $column);

        return null === $value ? null : (string) $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function int(array $row, string $column): int
    {
        return (int) self::string($row, $column);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function nullableInt(array $row, string $column): ?int
    {
        $value = self::nullableString($row, $column);

        return null === $value ? null : (int) $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function bool(array $row, string $column): bool
    {
        return '0' !== self::string($row, $column);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function float(array $row, string $column): float
    {
        return (float) self::string($row, $column);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function nullableFloat(array $row, string $column): ?float
    {
        $value = self::nullableString($row, $column);

        return null === $value ? null : (float) $value;
    }

    /**
     * A JSON column decoded to an array; NULL and non-array JSON give null.
     *
     * @param array<string, mixed> $row
     * @return array<mixed>|null
     */
    public static function json(array $row, string $column): ?array
    {
        $value = self::nullableString($row, $column);
        if (null === $value) {
            return null;
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function value(array $row, string $column): mixed
    {
        if (!array_key_exists($column, $row)) {
            $message = sprintf('Column %s is missing from the row.', $column);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A programming error, never output.
            throw new UnexpectedValueException($message);
        }

        return $row[$column];
    }
}
