<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Comments\Audio;

/**
 * The seal of a recording and its text (plan specs/audio-comments.md §5): `SHA-1(audio + text)` in hex, which the
 * widget computes when the recording ends. The server recomputes it over the base64 it received (without a prefix)
 * and the text exactly as it was sent, before cleaning.
 *
 * It stops an edited transcript in the widget's own flow; it holds no secret, so anyone can compute it for any text.
 * That is why every audio comment is held for a moderator (§6), whatever the seal says.
 */
final class AudioSeal
{
    /**
     * The seal of a recording and a text, lowercase hex.
     */
    public static function of(string $base64, string $text): string
    {
        return sha1($base64 . $text);
    }

    /**
     * Whether a request's `hash` seals this recording with this text. The hex may be in either case.
     */
    public static function matches(string $base64, string $text, mixed $hash): bool
    {
        if (!is_string($hash) || 1 !== preg_match('/^[0-9a-fA-F]{40}$/', $hash)) {
            return false;
        }

        return hash_equals(self::of($base64, $text), strtolower($hash));
    }
}
