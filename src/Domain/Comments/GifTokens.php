<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Comments;

/**
 * Whether a comment text holds a GIF, in one of the forms the widget's renderer turns into one (specs/services.md
 * §13.6): the picker's notation `![GIF](giphy|<id>)` (with an optional extra `|…` segment), a
 * `https://media.giphy.com/media/<id>/giphy.gif` URL or a `https://giphy.com/gifs/…-<id>` (or `/stickers/`) page.
 *
 * The widget's Markdown parser reads the text as CommonMark does, so the check reads it the same way first: backslash
 * escapes and entity and numeric character references are resolved (`giphy\|id`, `giphy&#124;id`), and the
 * notation counts wherever a link destination can hold it, whatever the spaces, angle brackets, title or reference
 * definition around it (security review S-24). A text that merely names `giphy|<id>` is refused too while GIFs are
 * off: erring that way keeps the switch and the gamification unlock from being bypassed.
 */
final class GifTokens
{
    private const PATTERNS = [
        '/giphy\s*\|\s*[A-Za-z0-9]/i',
        '#https?://media[0-9]*\.giphy\.com/media/#i',
        '#https?://(?:www\.)?giphy\.com/(?:gifs|stickers)/#i',
    ];

    /**
     * Whether the text holds at least one GIF.
     */
    public static function found(string $text): bool
    {
        $text = self::asParsed($text);
        foreach (self::PATTERNS as $pattern) {
            if (1 === preg_match($pattern, $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The text with CommonMark's backslash escapes of ASCII punctuation and its entity and numeric character
     * references resolved, repeatedly, so no layering of the two hides a GIF.
     */
    private static function asParsed(string $text): string
    {
        for ($round = 0; $round < 4; ++$round) {
            $resolved = html_entity_decode(
                (string) preg_replace('/\\\\([!-\/:-@\[-`{-~])/', '$1', $text),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            );
            if ($resolved === $text) {
                break;
            }
            $text = $resolved;
        }

        return $text;
    }
}
