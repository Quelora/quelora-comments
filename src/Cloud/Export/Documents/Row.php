<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export\Documents;

use UnexpectedValueException;

/**
 * Reads the columns of a row, failing loudly when one the mapper needs is missing (a schema the exporter does not
 * know), so a package never carries a silently incomplete document.
 */
final class Row
{
    /**
     * A NOT NULL column.
     *
     * @param array<string, string|null> $row
     * @throws UnexpectedValueException When the column is missing or NULL.
     */
    public static function text(array $row, string $column): string
    {
        $value = $row[$column] ?? null;
        if (null === $value) {
            $error = new UnexpectedValueException("Column {$column} is missing or NULL.");
            throw $error;
        }

        return $value;
    }

    /**
     * A nullable column.
     *
     * @param array<string, string|null> $row
     * @throws UnexpectedValueException When the column is missing.
     */
    public static function nullable(array $row, string $column): ?string
    {
        if (!array_key_exists($column, $row)) {
            $error = new UnexpectedValueException("Column {$column} is missing.");
            throw $error;
        }

        return $row[$column];
    }

    /**
     * Sets `$document[$field]` only when the column is not NULL: the "→ omit" rule of specs/data-model.md §1.4 for a
     * Mongo field without a default.
     *
     * @param array<string, mixed> $document
     * @param mixed                $value    The converted value, or null for a NULL column.
     */
    public static function unlessNull(array &$document, string $field, mixed $value): void
    {
        if (null !== $value) {
            $document[$field] = $value;
        }
    }
}
