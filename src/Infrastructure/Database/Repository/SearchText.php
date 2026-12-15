<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository;

use wpdb;

/**
 * Text a member or a moderator typed, made safe to send in a query: hex-encoded, for the server to convert back with
 * `CONVERT(UNHEX(%s) USING utf8mb4)`.
 *
 * wpdb refuses a query that holds non-ASCII text when the first table it names mixes ASCII and utf8mb4 columns, as
 * every table of the plugin does (ASCII ids, utf8mb4 text): it sees the table as ASCII, strips the text and answers
 * "Could not perform query because it contains invalid data", so a search with an accent, a typographic quote or an
 * emoji answered 500. The hex digits are ASCII, and the server compares the decoded text.
 *
 * In a statement:
 * - a substring search: `(%s = '' OR column LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci)` with
 *   contains() twice; the explicit collation ignores case and accents whatever the column's collation, and avoids
 *   mixing two implicit collations;
 * - an exact value: `(%s = '' OR column = CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_bin)` with hex() twice;
 * - FULLTEXT words: `AGAINST (CONVERT(UNHEX(%s) USING utf8mb4) IN BOOLEAN MODE)` with hex().
 */
final class SearchText
{
    /**
     * The hex-encoded text; '' for ''.
     */
    public static function hex(string $text): string
    {
        return bin2hex($text);
    }

    /**
     * The hex-encoded LIKE pattern of a substring search, `%text%` with the text's `%`, `_` and `\` escaped, so it
     * is matched as written; '' for no search.
     */
    public static function contains(wpdb $db, string $text): string
    {
        return '' === $text ? '' : bin2hex('%' . $db->esc_like($text) . '%');
    }
}
