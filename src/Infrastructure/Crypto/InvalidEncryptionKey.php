<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Crypto;

use RuntimeException;

/**
 * Raised when `QUELORA_COMMENTS_ENCRYPTION_KEY` is defined but is not 64 hexadecimal characters.
 *
 * A malformed constant is a configuration error, not a reason to fall back to the salt-derived key: secrets saved
 * with a silent fallback would become unreadable as soon as the administrator corrected the constant.
 */
final class InvalidEncryptionKey extends RuntimeException
{
    /**
     * The error for a malformed constant; the value itself is never part of the message.
     */
    public static function malformedConstant(): self
    {
        return new self(
            'QUELORA_COMMENTS_ENCRYPTION_KEY must be a 64-character hexadecimal string representing 32 bytes.'
        );
    }
}
