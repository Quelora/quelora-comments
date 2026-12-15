<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Admin;

use Quelora\Comments\Infrastructure\Database\Repository\Repository;

/**
 * The page a paginated admin list asks for (`page`, `limit`), as the original's `+page` / `+limit` read them, and the
 * `pagination` object the lists answer with (specs/admin-api.md P1, P6, M1, U1).
 *
 * Pages hold at most 100 rows, as every list of the plugin (docs/conventions.md); a missing or invalid page number
 * or size takes the default (the original failed on them).
 *
 * @immutable
 */
final class ListPage
{
    /**
     * @param int $page  1-based page number.
     * @param int $limit Rows per page, 1 to 100.
     */
    private function __construct(public int $page, public int $limit)
    {
    }

    /**
     * The page of a request's query.
     *
     * @param array<string, mixed> $query The query parameters.
     */
    public static function of(array $query, int $defaultLimit = 10): self
    {
        return new self(
            self::positive($query['page'] ?? null, 1),
            min(Repository::MAX_PAGE, self::positive($query['limit'] ?? null, $defaultLimit))
        );
    }

    /**
     * Rows before this page.
     */
    public function offset(): int
    {
        return ($this->page - 1) * $this->limit;
    }

    /**
     * Number of pages of a list.
     */
    public function totalPages(int $total): int
    {
        return (int) ceil($total / $this->limit);
    }

    /**
     * `{totalItems, totalPages, currentPage, itemsPerPage, hasNext, hasPrevious}` (P1, P6, U1).
     *
     * @return array{totalItems: int, totalPages: int, currentPage: int, itemsPerPage: int, hasNext: bool,
     *               hasPrevious: bool}
     */
    public function pagination(int $total): array
    {
        $pages = $this->totalPages($total);

        return $this->counts($total) + [
            'hasNext' => $this->page < $pages,
            'hasPrevious' => $this->page > 1,
        ];
    }

    /**
     * `{totalItems, totalPages, currentPage, itemsPerPage}`: the pagination of the reports list (M1), which has no
     * `hasNext` and `hasPrevious`.
     *
     * @return array{totalItems: int, totalPages: int, currentPage: int, itemsPerPage: int}
     */
    public function counts(int $total): array
    {
        return [
            'totalItems' => $total,
            'totalPages' => $this->totalPages($total),
            'currentPage' => $this->page,
            'itemsPerPage' => $this->limit,
        ];
    }

    /**
     * A positive whole number from the query, or the default.
     */
    private static function positive(mixed $value, int $default): int
    {
        return is_string($value) && 1 === preg_match('/^\d{1,9}$/D', $value) && (int) $value > 0
            ? (int) $value
            : $default;
    }
}
