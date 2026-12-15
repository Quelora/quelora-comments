<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http;

/**
 * One page of a keyset-paginated list (`/thread`, `/replies`; specs/public-api.md §2.10): the query fetches one row
 * more than the page holds, and that extra row only says whether there is a next page.
 *
 * @template T
 */
final class KeysetPage
{
    /**
     * Page size of comment lists: the original's `LIMIT_COMMENTS` default, not settable by the client.
     */
    public const SIZE = 15;

    /**
     * @param list<T> $items   The page.
     * @param bool    $hasMore Whether a next page exists.
     */
    private function __construct(public array $items, public bool $hasMore)
    {
    }

    /**
     * Rows to ask the query for, to fill a page of `$limit` and learn whether more exist.
     */
    public static function fetchSize(int $limit = self::SIZE): int
    {
        return $limit + 1;
    }

    /**
     * The page from rows fetched with fetchSize().
     *
     * @template U
     * @param list<U> $rows
     * @return self<U>
     */
    public static function fromRows(array $rows, int $limit = self::SIZE): self
    {
        return new self(array_slice($rows, 0, $limit), count($rows) > $limit);
    }

    /**
     * A page that never offers more, whatever was fetched (`includeLast=true`, open question Q5 kept as in the
     * original).
     *
     * @template U
     * @param list<U> $rows
     * @return self<U>
     */
    public static function withoutMore(array $rows): self
    {
        return new self($rows, false);
    }

    /**
     * The last item, whose id the response returns as the cursor (`lastCommentId`), or null for an empty page.
     *
     * @return T|null
     */
    public function last(): mixed
    {
        return [] === $this->items ? null : $this->items[count($this->items) - 1];
    }
}
