<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Crypto;

use RuntimeException;

/**
 * Raised when a stored cipher cannot be turned back into its secret: it is malformed, or it was written with another
 * key (typically after the WordPress salts were rotated without `QUELORA_COMMENTS_ENCRYPTION_KEY`).
 *
 * Callers treat the secret as missing and ask the administrator to enter it again (specs/data-model.md §11.1).
 */
final class UndecryptableSecret extends RuntimeException
{
    /**
     * The error for one stored cipher; neither the cipher nor the key is part of the message.
     */
    public static function create(): self
    {
        return new self('The stored secret cannot be decrypted.');
    }
}
