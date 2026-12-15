<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Crypto;

use RuntimeException;

/**
 * Raised when the PHP OpenSSL extension, which WordPress does not require, is missing or fails to encrypt.
 */
final class CryptoUnavailable extends RuntimeException
{
    /**
     * The error for a site whose PHP has no OpenSSL extension.
     */
    public static function missingExtension(): self
    {
        return new self('The PHP OpenSSL extension is required to store secrets.');
    }

    /**
     * The error for an OpenSSL call that failed although its input was valid.
     */
    public static function encryptionFailed(): self
    {
        return new self('OpenSSL could not encrypt the secret.');
    }
}
