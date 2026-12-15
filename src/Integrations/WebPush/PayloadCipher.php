<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\WebPush;

use Closure;
use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are codes, never output.

/**
 * Encrypts a push message for one browser subscription (RFC 8291, "Message Encryption for Web Push"), in the
 * `aes128gcm` content coding of RFC 8188, in one record:
 *
 * 1. A new ephemeral P-256 key pair and a random 16-byte salt for every message.
 * 2. `ecdh_secret` = ECDH(ephemeral private key, the browser's `p256dh` key).
 * 3. `IKM` = HKDF-SHA-256(salt = the browser's `auth` secret, IKM = ecdh_secret,
 *    info = "WebPush: info" || 0x00 || ua_public || as_public, 32 bytes).
 * 4. `CEK` = HKDF(salt, IKM, "Content-Encoding: aes128gcm" || 0x00, 16 bytes);
 *    `NONCE` = HKDF(salt, IKM, "Content-Encoding: nonce" || 0x00, 12 bytes).
 * 5. The record is the plaintext, the last-record delimiter 0x02 (no padding), AES-128-GCM with a 16-byte tag.
 * 6. The body is the header `salt || rs (uint32, 4096) || idlen (65) || as_public`, then the record.
 *
 * The key pair and the salt come from seams the tests replace with the values of RFC 8291 Appendix A.
 */
final class PayloadCipher
{
    /** The record size written in the header. */
    public const RECORD_SIZE = 4096;

    /**
     * The longest plaintext: push services accept bodies of 4096 bytes, of which the header takes 86 and the
     * delimiter and the tag 17.
     */
    public const MAX_PLAINTEXT = 3993;

    private const SALT_BYTES = 16;

    private const AUTH_BYTES = 16;

    /** @var Closure(): array{string, string} */
    private Closure $keyPair;

    /** @var Closure(): string */
    private Closure $salt;

    /**
     * @param (Closure(): array{string, string})|null $keyPair The ephemeral [private, public] key pair; a new one by
     *                                                         default.
     * @param (Closure(): string)|null                $salt    The 16-byte salt; random by default.
     */
    public function __construct(?Closure $keyPair = null, ?Closure $salt = null)
    {
        $this->keyPair = $keyPair ?? static fn (): array => P256::generate();
        $this->salt = $salt ?? static fn (): string => random_bytes(self::SALT_BYTES);
    }

    /**
     * The encrypted body for the subscription whose keys are given.
     *
     * @param string $plaintext The message (JSON).
     * @param string $uaPublic  The subscription's `p256dh` key, 65 bytes.
     * @param string $authSecret The subscription's `auth` secret, 16 bytes.
     * @throws InvalidArgumentException When the message is too long or a key has the wrong size.
     * @throws CryptoUnavailable        When OpenSSL fails.
     */
    public function encrypt(string $plaintext, string $uaPublic, string $authSecret): string
    {
        if (strlen($plaintext) > self::MAX_PLAINTEXT) {
            throw new InvalidArgumentException('The push message is too long.');
        }
        if (P256::PUBLIC_KEY_BYTES !== strlen($uaPublic) || self::AUTH_BYTES !== strlen($authSecret)) {
            throw new InvalidArgumentException('The subscription keys have the wrong size.');
        }
        [$asPrivate, $asPublic] = ($this->keyPair)();
        $salt = ($this->salt)();
        if (self::SALT_BYTES !== strlen($salt)) {
            throw new InvalidArgumentException('The salt has the wrong size.');
        }
        $secret = P256::sharedSecret($asPrivate, $asPublic, $uaPublic);
        $keys = self::keys($secret, $authSecret, $uaPublic, $asPublic, $salt);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext . "\x02",
            'aes-128-gcm',
            $keys['cek'],
            OPENSSL_RAW_DATA,
            $keys['nonce'],
            $tag,
            '',
            16
        );
        if (false === $ciphertext) {
            throw CryptoUnavailable::encryptionFailed();
        }

        return $salt . pack('N', self::RECORD_SIZE) . chr(P256::PUBLIC_KEY_BYTES) . $asPublic . $ciphertext . $tag;
    }

    /**
     * The content encryption key and the nonce (RFC 8291 §3.3, §3.4; RFC 8188 §2.2, §2.3).
     *
     * @return array{cek: string, nonce: string}
     */
    public static function keys(
        string $ecdhSecret,
        string $authSecret,
        string $uaPublic,
        string $asPublic,
        string $salt
    ): array {
        $ikm = hash_hkdf('sha256', $ecdhSecret, 32, "WebPush: info\x00" . $uaPublic . $asPublic, $authSecret);

        return [
            'cek' => hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt),
            'nonce' => hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt),
        ];
    }
}
