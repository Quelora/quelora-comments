<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Posts;

use Quelora\Comments\Infrastructure\Database\Repository\Guard;

/**
 * What the admin post list asks of the posts table (specs/admin-api.md P1): the posts of one deletion status, created
 * within optional bounds, in the order of one column with `_id` descending as tie-breaker.
 *
 * Filters on the configuration are not here: the stored `config` holds only a post's overrides (decision D71), so
 * they are applied to the effective configuration by the caller.
 *
 * @immutable
 */
final class PostListing
{
    /** Columns the list may be sorted by. `_id` alone is the order of a sort field the original did not have. */
    public const SORT_COLUMNS = [
        '_id',
        'created_at',
        'title',
        'description',
        'likesCount',
        'sharesCount',
        'commentCount',
        'deletion_movedToTrashAt',
    ];

    /**
     * @param string      $status      A deletion status (PostRecord::STATUSES).
     * @param string      $sortColumn  One of SORT_COLUMNS.
     * @param bool        $ascending   Order of the sort column; ties are always `_id` descending.
     * @param string|null $createdFrom Earliest `created_at`, inclusive (`datetime(3)`, UTC), or null.
     * @param string|null $createdTo   Latest `created_at`, inclusive, or null.
     * @throws \InvalidArgumentException When the status or the column is unknown (programming errors).
     */
    public function __construct(
        public string $status,
        public string $sortColumn = 'created_at',
        public bool $ascending = false,
        public ?string $createdFrom = null,
        public ?string $createdTo = null
    ) {
        Guard::oneOf('deletion_status', $status, PostRecord::STATUSES);
        Guard::oneOf('sort column', $sortColumn, self::SORT_COLUMNS);
    }
}
