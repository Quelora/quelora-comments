<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\NativeComments;

use Quelora\Comments\Domain\Comments\TextCleaner;

/**
 * The text a native comment is imported with: plain text, cleaned as every Quelora comment is (TextCleaner,
 * specs/data-model.md §5.3), so the widget shows it as it shows any other comment and no HTML reaches the table.
 *
 * WordPress stores a comment's content as filtered HTML: the tags its commenters may use (links, emphasis, quotes)
 * and entities (`&amp;`, `&lt;`). Line breaks written as tags become newlines, entities are decoded, then the tags
 * go: what a reader saw, as text. Text that only looked like a tag once decoded (`&lt;b&gt;`) goes too, as it would
 * when typed in the widget. Long runs of blank lines are collapsed.
 */
final class NativeText
{
    /**
     * @param TextCleaner $cleaner The comment text cleaner.
     */
    public function __construct(private TextCleaner $cleaner)
    {
    }

    /**
     * The plain text of a comment's content; empty when nothing is left.
     */
    public function plain(string $content): string
    {
        $text = preg_replace('#<br\s*/?>|</p\s*>#i', "\n", $content) ?? $content;
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $cleaned = $this->cleaner->clean($text);

        return preg_replace("/\n[ \t]*\n(?:[ \t]*\n)+/", "\n\n", $cleaned) ?? $cleaned;
    }
}
