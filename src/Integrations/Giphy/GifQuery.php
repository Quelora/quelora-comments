<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Giphy;

use Quelora\Comments\Infrastructure\Text\JsString;

/**
 * The query parameters of `GET /giphy/search` and `GET /giphy/trending` as the original read them
 * (`giphyController.js`, specs/public-api.md §7).
 */
final class GifQuery
{
    /** Longest search text kept, in UTF-16 code units (`MAX_QUERY_LENGTH`). */
    public const MAX_QUERY_LENGTH = 100;

    /**
     * `String(req.query.q || '').trim().toLowerCase().substring(0, 100)`: the search text, `''` when there is none.
     * Repeated keys arrive as a list, which `String()` joins with commas.
     */
    public static function text(mixed $raw): string
    {
        if (null === $raw || '' === $raw || false === $raw) {
            return '';
        }
        $text = mb_strtolower(JsString::trim(JsString::of($raw)), 'UTF-8');

        return self::cut($text, self::MAX_QUERY_LENGTH);
    }

    /**
     * `parseInt(first(offset) ?? '0', 10)` limited to the allowed offsets: the offset, or null when it is not one of
     * 0, 40 and 80 (`"40abc"` is 40, `"abc"` and `""` are not numbers).
     */
    public static function offset(mixed $raw): ?int
    {
        if (is_array($raw)) {
            $raw = [] === $raw ? null : reset($raw);
        }
        $text = null === $raw ? '0' : JsString::of($raw);
        if (1 !== preg_match('/^([+-]?)(\d+)/', JsString::trim($text), $digits)) {
            return null;
        }
        $magnitude = ltrim($digits[2], '0');
        if ('' === $magnitude) {
            // `0`, and `-0`, which `includes()` finds as 0.
            return 0;
        }
        if ('-' === $digits[1] || strlen($magnitude) > 9) {
            return null;
        }
        $offset = (int) $magnitude;

        return in_array($offset, self::allowedOffsets(), true) ? $offset : null;
    }

    /**
     * `ALLOWED_OFFSETS`: one page of results after another, up to the last page.
     *
     * @return list<int>
     */
    public static function allowedOffsets(): array
    {
        return array_map(
            static fn (int $page): int => $page * GifSearch::PAGE_SIZE,
            range(0, GifSearch::MAX_PAGES - 1)
        );
    }

    /**
     * `substring(0, $length)` in UTF-16 code units; a character outside the Basic Multilingual Plane that would be
     * split is left out.
     */
    private static function cut(string $text, int $length): string
    {
        if (JsString::length($text) <= $length) {
            return $text;
        }
        $kept = '';
        $units = 0;
        foreach (mb_str_split($text, 1, 'UTF-8') as $character) {
            $units += strlen($character) > 3 ? 2 : 1;
            if ($units > $length) {
                break;
            }
            $kept .= $character;
        }

        return $kept;
    }
}
