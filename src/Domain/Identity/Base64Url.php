<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

/**
 * The base64url alphabet without padding (RFC 7515 §2), as JSON Web Tokens encode their three parts.
 */
final class Base64Url
{
    /**
     * Encodes bytes without `=` padding.
     */
    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * Decodes a strictly formed part, or returns null.
     *
     * Padding, whitespace and the standard alphabet's `+` and `/` are refused: a token has exactly one spelling, so a
     * tampered copy cannot pass for the original by differing only in characters a lenient decoder would skip.
     */
    public static function decode(string $text): ?string
    {
        if ('' === $text || 1 !== preg_match('/^[A-Za-z0-9_-]+$/D', $text) || 1 === strlen($text) % 4) {
            return null;
        }
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);
        if (false === $bytes || self::encode($bytes) !== $text) {
            // The last character can carry unused bits; a non-canonical spelling of the same bytes is refused too.
            return null;
        }

        return $bytes;
    }
}
