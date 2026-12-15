<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\WebPush;

use InvalidArgumentException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are fixed texts, never output.

/**
 * Raised when a push key file (PushKeyFile) cannot be imported. reason() is the code the admin API answers; the
 * message is a fixed English sentence. Neither ever carries a key.
 */
final class InvalidPushKeyFile extends InvalidArgumentException
{
    private function __construct(private string $reason, string $message)
    {
        parent::__construct($message);
    }

    /**
     * The code the admin API answers (`invalid_format`, `unsupported_version`, `invalid_encoding`,
     * `invalid_private_key`, `invalid_public_key`, `key_mismatch`).
     */
    public function reason(): string
    {
        return $this->reason;
    }

    /**
     * Not a push key file: not a JSON object, or another `format`.
     */
    public static function format(): self
    {
        return new self('invalid_format', 'The file is not a Quelora push key file.');
    }

    /**
     * A `version` this plugin does not read.
     */
    public static function version(): self
    {
        return new self('unsupported_version', 'This version of the push key file is not supported.');
    }

    /**
     * A key that is not a base64url string.
     *
     * @param string $field `publicKey` or `privateKey`.
     */
    public static function encoding(string $field): self
    {
        return new self('invalid_encoding', sprintf('%s is not base64url text.', $field));
    }

    /**
     * A private key that is not a P-256 scalar (32 bytes, from 1 to n − 1).
     */
    public static function privateKey(): self
    {
        return new self('invalid_private_key', 'privateKey is not a 32-byte P-256 private key.');
    }

    /**
     * A public key that is not an uncompressed P-256 point (65 bytes, on the curve).
     */
    public static function publicKey(): self
    {
        return new self('invalid_public_key', 'publicKey is not a 65-byte uncompressed P-256 public key.');
    }

    /**
     * Two valid keys that are not one pair.
     */
    public static function mismatch(): self
    {
        return new self('key_mismatch', 'publicKey is not the public key of privateKey.');
    }
}
