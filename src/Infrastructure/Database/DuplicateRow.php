<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database;

use RuntimeException;

/**
 * A write was refused by a unique index: the row (or the relation it records) already exists.
 *
 * Callers decide what a duplicate means (a lost race to create a profile, a second like, a name collision), so the
 * name of the violated index is part of the exception. It deliberately does not extend DatabaseError: a duplicate is
 * an expected outcome of concurrent requests, not a broken database.
 */
final class DuplicateRow extends RuntimeException
{
    /**
     * @param string $table Full name of the table written to.
     * @param string $key   Name of the violated index (`PRIMARY` for the primary key).
     */
    public function __construct(private string $table, private string $key)
    {
        parent::__construct(sprintf('Duplicate row in %1$s for unique index %2$s.', $table, $key));
    }

    /**
     * Full name of the table written to.
     */
    public function table(): string
    {
        return $this->table;
    }

    /**
     * Name of the violated index, without the table qualifier MySQL 8 adds.
     */
    public function key(): string
    {
        return $this->key;
    }
}
