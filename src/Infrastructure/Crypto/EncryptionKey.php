<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Crypto;

/**
 * The 32-byte AES-256 key for stored secrets (decision D11, specs/data-model.md §11.1).
 *
 * The raw bytes never leave this object except towards OpenSSL; debug output shows nothing of them.
 *
 * @immutable
 */
final class EncryptionKey
{
    /**
     * Prefix that separates this derivation from any other use of the same WordPress salt.
     */
    private const SALT_CONTEXT = 'quelora-comments|';

    private function __construct(private string $bytes)
    {
    }

    /**
     * The key in force: the `QUELORA_COMMENTS_ENCRYPTION_KEY` constant when it is defined (the cloud's
     * `ENCRYPTION_KEY` format, so a site can share the cloud's key), otherwise derived from `wp_salt('auth')`.
     *
     * @param mixed  $constant Value of the constant, or null when it is not defined.
     * @param string $authSalt `wp_salt('auth')`.
     *
     * @throws InvalidEncryptionKey When the constant is defined but malformed.
     */
    public static function resolve(mixed $constant, string $authSalt): self
    {
        if (null === $constant) {
            return self::fromAuthSalt($authSalt);
        }
        if (!is_string($constant)) {
            throw InvalidEncryptionKey::malformedConstant();
        }

        return self::fromHex($constant);
    }

    /**
     * A key given as 64 hexadecimal characters, like the cloud's `ENCRYPTION_KEY`.
     *
     * @throws InvalidEncryptionKey When the value is not 64 hexadecimal characters.
     */
    public static function fromHex(string $hex): self
    {
        if (1 !== preg_match('/^[0-9a-fA-F]{64}\z/', $hex)) {
            throw InvalidEncryptionKey::malformedConstant();
        }

        return new self((string) hex2bin($hex));
    }

    /**
     * The fallback key: SHA-256 of a fixed context and the WordPress `auth` salt.
     *
     * Rotating the salts changes this key and makes the stored secrets unreadable; they then have to be entered
     * again, which the settings screen explains (D11).
     */
    public static function fromAuthSalt(string $authSalt): self
    {
        return new self(hash('sha256', self::SALT_CONTEXT . $authSalt, true));
    }

    /**
     * The raw 32 bytes, for the cipher only.
     */
    public function bytes(): string
    {
        return $this->bytes;
    }

    /**
     * Keeps the key out of var_dump(), print_r() and error reports.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['bytes' => '(hidden)'];
    }
}
