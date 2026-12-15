<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Crypto;

use InvalidArgumentException;

/**
 * Encrypts secrets for storage in the format of the original `quelora-common/utils/cipher.js`, so that ciphers stay
 * readable by the cloud when both share a key: AES-256-CBC, random 16-byte IV, PKCS#7 padding, UTF-8 plaintext,
 * stored as `hex(iv) . ':' . hex(ciphertext)` in lowercase (specs/data-model.md §11.1).
 *
 * CBC without a MAC is the original's format and is kept for compatibility. Its weaknesses matter little here: the
 * ciphers sit in `wp_options`, where an attacker who can tamper with them can already change the site.
 */
final class SecretCipher
{
    private const METHOD = 'aes-256-cbc';

    private const IV_BYTES = 16;

    /**
     * @param KeySource $keys Resolved on first use only.
     */
    public function __construct(private KeySource $keys)
    {
    }

    /**
     * Encrypts a non-empty secret with a fresh random IV.
     *
     * @throws InvalidArgumentException When the secret is empty (the original never encrypts empty strings).
     * @throws InvalidEncryptionKey     When the configured key is malformed.
     * @throws CryptoUnavailable        When OpenSSL is missing or fails.
     */
    public function encrypt(string $plaintext): string
    {
        if ('' === $plaintext) {
            throw new InvalidArgumentException('An empty secret is not encrypted.');
        }
        self::requireOpenSsl();

        $iv = random_bytes(self::IV_BYTES);
        $ciphertext = openssl_encrypt($plaintext, self::METHOD, $this->keys->key()->bytes(), OPENSSL_RAW_DATA, $iv);
        if (false === $ciphertext) {
            self::clearOpenSslErrors();
            throw CryptoUnavailable::encryptionFailed();
        }

        return bin2hex($iv) . ':' . bin2hex($ciphertext);
    }

    /**
     * Decrypts a stored cipher.
     *
     * Like the original, only the first two `:`-separated parts are read. Anything that does not decrypt to valid
     * UTF-8 is rejected: CBC has no integrity check, and a wrong key passes the padding check about once in 256
     * attempts, producing bytes that are almost never valid UTF-8.
     *
     * @throws UndecryptableSecret  When the cipher is malformed or was written with another key.
     * @throws InvalidEncryptionKey When the configured key is malformed.
     * @throws CryptoUnavailable    When OpenSSL is missing.
     */
    public function decrypt(string $stored): Secret
    {
        self::requireOpenSsl();

        $parts = explode(':', $stored, 3);
        if (count($parts) < 2) {
            throw UndecryptableSecret::create();
        }
        $iv = self::fromHex($parts[0]);
        $ciphertext = self::fromHex($parts[1]);
        if (null === $iv || null === $ciphertext || self::IV_BYTES !== strlen($iv) || '' === $ciphertext) {
            throw UndecryptableSecret::create();
        }

        $plaintext = openssl_decrypt($ciphertext, self::METHOD, $this->keys->key()->bytes(), OPENSSL_RAW_DATA, $iv);
        if (false === $plaintext || 1 !== preg_match('//u', $plaintext)) {
            self::clearOpenSslErrors();
            throw UndecryptableSecret::create();
        }

        return Secret::of($plaintext);
    }

    /**
     * Bytes of a hexadecimal string, or null when it is not one.
     */
    private static function fromHex(string $hex): ?string
    {
        if ('' === $hex || 0 !== strlen($hex) % 2 || !ctype_xdigit($hex)) {
            return null;
        }
        $bytes = hex2bin($hex);

        return false === $bytes ? null : $bytes;
    }

    /**
     * @throws CryptoUnavailable When the OpenSSL extension is not loaded.
     */
    private static function requireOpenSsl(): void
    {
        if (!function_exists('openssl_encrypt')) {
            throw CryptoUnavailable::missingExtension();
        }
    }

    /**
     * Drains OpenSSL's error queue, which would otherwise surface in the next, unrelated openssl_error_string() call.
     */
    private static function clearOpenSslErrors(): void
    {
        while (false !== openssl_error_string()) {
            // Nothing to do: reading an error removes it from the queue.
        }
    }
}
