<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Comments;

use Closure;
use Quelora\Comments\Infrastructure\Text\JsString;

/**
 * `cleanAndValidateText` (specs/services.md §2, specs/data-model.md §5.3): the text a comment is stored with.
 *
 * Tags are removed with WordPress's own function (decision D21), which leaves a `<` that opens no tag alone: the
 * original's pattern `<[^>]*>?` cut `a < b and c` down to `a `. Fenced code blocks and code spans are kept as written
 * (decision D133 item 8, CodeSegments): `if (a<b && c>d) {}` or `List<String>` would otherwise lose what looks like a
 * tag. That is safe because every place that shows comment text escapes it (the widget's parser, the no-JavaScript
 * list, e-mails, the admin screens). The character filter is the original's, on the whole text: letters, numbers,
 * punctuation, symbols, whitespace and the two emoji joiners stay; combining marks, controls and format characters
 * go.
 */
final class TextCleaner
{
    /**
     * Everything but the kept classes (specs/data-model.md §5.3).
     */
    private const DROPPED = '/[^\p{L}\p{N}\p{P}\p{S}\s\p{Z}\x{FEFF}\x{200D}\x{FE0F}]/u';

    /** @var Closure(string): string */
    private Closure $stripTags;

    /**
     * @param Closure(string): string $stripTags Removes HTML tags (wp_strip_all_tags() in WordPress).
     */
    public function __construct(Closure $stripTags)
    {
        $this->stripTags = $stripTags;
    }

    /**
     * The cleaned text; an empty string when nothing is left (or the value was not text), which the pipeline refuses.
     */
    public function clean(mixed $text): string
    {
        // The original read `req.body.text` as it came: anything but a non-empty string has no text to keep.
        if (!is_string($text) || '' === $text) {
            return '';
        }
        $cleaned = $this->withoutTags(JsString::trim($text));
        $filtered = preg_replace(self::DROPPED, '', $cleaned);

        // Invalid UTF-8 makes the pattern fail; JSON input cannot carry it, so such a value has nothing to keep.
        return null === $filtered ? '' : $filtered;
    }

    /**
     * The text with the tags removed outside code. Without code, the whole text goes through the stripper, as before.
     */
    private function withoutTags(string $text): string
    {
        $segments = CodeSegments::split($text);
        if ([] === array_filter($segments, static fn (array $segment): bool => $segment['code'])) {
            return ($this->stripTags)($text);
        }
        $cleaned = '';
        foreach ($segments as $segment) {
            $cleaned .= $segment['code'] ? $segment['text'] : $this->stripKeepingEdges($segment['text']);
        }

        // The stripper trims the whole text; here only text around the code may have left space at the ends.
        return trim($cleaned);
    }

    /**
     * Strips the tags of text next to code and keeps the white space at its edges, which the stripper would trim.
     */
    private function stripKeepingEdges(string $text): string
    {
        $space = " \t\n\r\0\x0B";
        $leading = strspn($text, $space);
        if ($leading === strlen($text)) {
            return $text;
        }
        $trailing = strlen($text) - strlen(rtrim($text, $space));

        return substr($text, 0, $leading)
            . ($this->stripTags)(substr($text, $leading, strlen($text) - $leading - $trailing))
            . substr($text, strlen($text) - $trailing);
    }
}
