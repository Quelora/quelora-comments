<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation;

use Closure;

/**
 * The banned words filter (decision D22, specs/services.md §4): the site's and the post's lists together, matched
 * as whole words, ignoring case and accents. The original stored the lists and never read them.
 */
final class BannedWords
{
    /** @var Closure(string): string */
    private Closure $foldAccents;

    /**
     * @param Closure(string): string $foldAccents Replaces accented letters by their base letters
     *                                             (remove_accents() in WordPress).
     */
    public function __construct(Closure $foldAccents)
    {
        $this->foldAccents = $foldAccents;
    }

    /**
     * Whether the text contains one of the words.
     *
     * @param list<string> $words Both lists, in any order; empty and duplicate entries are ignored.
     */
    public function found(string $text, array $words): bool
    {
        $haystack = $this->fold($text);
        foreach (array_unique($words) as $word) {
            $needle = trim($this->fold($word));
            if ('' === $needle) {
                continue;
            }
            // Letters and digits around the match would make it part of a longer word.
            $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($needle, '/') . '(?![\p{L}\p{N}])/u';
            if (1 === preg_match($pattern, $haystack)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lower case without accents, so `Café` and `cafe` match.
     */
    private function fold(string $value): string
    {
        return mb_strtolower(($this->foldAccents)($value), 'UTF-8');
    }
}
