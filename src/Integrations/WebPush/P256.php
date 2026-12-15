<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\WebPush;

use OpenSSLAsymmetricKey;
use Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are codes, never output.

/**
 * The NIST P-256 curve (`prime256v1`) as Web Push uses it, with PHP's OpenSSL extension only: raw keys as the
 * browsers and the push services spell them (an uncompressed point of 65 bytes, `0x04 || X || Y`, and a private
 * scalar of 32 bytes), converted to the DER structures OpenSSL reads.
 *
 * - ECDH (RFC 8291 §3.1): openssl_pkey_derive() of our private key and the browser's public key.
 * - ECDSA with SHA-256 (ES256, RFC 7518 §3.4, for the VAPID token of RFC 8292): openssl_sign() gives a DER
 *   `SEQUENCE { INTEGER r, INTEGER s }`, which JWS spells as `r || s`, 32 bytes each.
 *
 * No key is ever written to a file: OpenSSL reads them from PEM strings in memory.
 */
final class P256
{
    /** Bytes of an uncompressed public key. */
    public const PUBLIC_KEY_BYTES = 65;

    /** Bytes of a private scalar, and of each coordinate. */
    public const SCALAR_BYTES = 32;

    /**
     * DER of `SubjectPublicKeyInfo` up to the key bits: id-ecPublicKey, prime256v1, BIT STRING of 66 bytes.
     */
    private const SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /**
     * DER of an RFC 5915 `ECPrivateKey` before the scalar: SEQUENCE of 0x77 bytes, version 1, OCTET STRING of 32.
     */
    private const SEC1_PREFIX = '30770201010420';

    /**
     * DER of an RFC 5915 `ECPrivateKey` between the scalar and the public key: [0] prime256v1, [1] BIT STRING.
     */
    private const SEC1_MIDDLE = 'a00a06082a8648ce3d030107a144034200';

    /**
     * DER of an RFC 5915 `ECPrivateKey` without its optional public key, before the scalar: SEQUENCE of 0x31 bytes,
     * version 1, OCTET STRING of 32. The curve ([0] prime256v1) follows the scalar.
     */
    private const SEC1_SCALAR_ONLY_PREFIX = '30310201010420';

    /** DER of the `[0] prime256v1` parameters. */
    private const SEC1_CURVE = 'a00a06082a8648ce3d030107';

    /** The order n of the curve's base point, big-endian: a private scalar is a number from 1 to n − 1. */
    private const ORDER = 'ffffffff00000000ffffffffffffffffbce6faada7179e84f3b9cac2fc632551';

    /**
     * Whether `$raw` is an uncompressed point that OpenSSL accepts as a P-256 public key (on the curve).
     */
    public static function isPublicKey(string $raw): bool
    {
        if (self::PUBLIC_KEY_BYTES !== strlen($raw) || "\x04" !== $raw[0]) {
            return false;
        }
        $key = openssl_pkey_get_public(self::publicPem($raw));
        self::clearErrors();

        return false !== $key;
    }

    /**
     * Whether `$raw` is a private scalar of the curve: 32 bytes, big-endian, from 1 to n − 1.
     */
    public static function isPrivateKey(string $raw): bool
    {
        // Equal lengths, so strcmp() compares the numbers byte by byte.
        return self::SCALAR_BYTES === strlen($raw)
            && str_repeat("\x00", self::SCALAR_BYTES) !== $raw
            && strcmp($raw, (string) hex2bin(self::ORDER)) < 0;
    }

    /**
     * The public key of a private scalar (d · G, uncompressed), or null when `$privateKey` is not a scalar of the
     * curve. OpenSSL computes the point when it reads an `ECPrivateKey` without one (RFC 5915 makes it optional).
     *
     * @throws CryptoUnavailable When the OpenSSL extension is not loaded.
     */
    public static function publicKeyOf(string $privateKey): ?string
    {
        self::requireOpenSsl();
        if (!self::isPrivateKey($privateKey)) {
            return null;
        }
        $der = (string) hex2bin(self::SEC1_SCALAR_ONLY_PREFIX) . $privateKey . (string) hex2bin(self::SEC1_CURVE);
        $key = openssl_pkey_get_private(self::pem('EC PRIVATE KEY', $der));
        $details = false === $key ? false : openssl_pkey_get_details($key);
        $ec = is_array($details) && is_array($details['ec'] ?? null) ? $details['ec'] : [];
        if (!isset($ec['x'], $ec['y']) || !is_string($ec['x']) || !is_string($ec['y'])) {
            self::clearErrors();
            return null;
        }

        return "\x04" . self::pad($ec['x']) . self::pad($ec['y']);
    }

    /**
     * A new key pair: [private scalar, uncompressed public key].
     *
     * @return array{string, string}
     * @throws CryptoUnavailable When OpenSSL cannot create an EC key.
     */
    public static function generate(): array
    {
        self::requireOpenSsl();
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $details = false === $key ? false : openssl_pkey_get_details($key);
        $ec = is_array($details) && is_array($details['ec'] ?? null) ? $details['ec'] : [];
        if (!isset($ec['d'], $ec['x'], $ec['y']) || !is_string($ec['d'])) {
            self::clearErrors();
            throw CryptoUnavailable::encryptionFailed();
        }
        // OpenSSL gives the numbers without leading zero bytes.
        $d = self::pad((string) $ec['d']);

        return [$d, "\x04" . self::pad((string) $ec['x']) . self::pad((string) $ec['y'])];
    }

    /**
     * The ECDH shared secret (the X coordinate of d · peer, 32 bytes).
     *
     * @param string $privateKey Our private scalar.
     * @param string $publicKey  Our public key, which the DER of the private key carries.
     * @param string $peerKey    The other side's public key.
     * @throws CryptoUnavailable When OpenSSL refuses a key or the derivation.
     */
    public static function sharedSecret(string $privateKey, string $publicKey, string $peerKey): string
    {
        self::requireOpenSsl();
        $private = self::privateKey($privateKey, $publicKey);
        $peer = openssl_pkey_get_public(self::publicPem($peerKey));
        $secret = false === $peer ? false : openssl_pkey_derive($peer, $private);
        if (!is_string($secret) || self::SCALAR_BYTES !== strlen($secret)) {
            self::clearErrors();
            throw CryptoUnavailable::encryptionFailed();
        }

        return $secret;
    }

    /**
     * An ES256 signature of `$data`, `r || s` (64 bytes).
     *
     * @throws CryptoUnavailable When OpenSSL refuses the key or the signature.
     */
    public static function sign(string $data, string $privateKey, string $publicKey): string
    {
        self::requireOpenSsl();
        $der = '';
        if (!openssl_sign($data, $der, self::privateKey($privateKey, $publicKey), OPENSSL_ALGO_SHA256)) {
            self::clearErrors();
            throw CryptoUnavailable::encryptionFailed();
        }
        $raw = self::derToRaw((string) $der);
        if (null === $raw) {
            throw CryptoUnavailable::encryptionFailed();
        }

        return $raw;
    }

    /**
     * Whether `$signature` (`r || s`) is a valid ES256 signature of `$data` by `$publicKey`.
     */
    public static function verify(string $data, string $signature, string $publicKey): bool
    {
        if (2 * self::SCALAR_BYTES !== strlen($signature) || !self::isPublicKey($publicKey)) {
            return false;
        }
        $key = openssl_pkey_get_public(self::publicPem($publicKey));
        $result = false === $key ? 0 : openssl_verify($data, self::rawToDer($signature), $key, OPENSSL_ALGO_SHA256);
        self::clearErrors();

        return 1 === $result;
    }

    /**
     * The PEM of a public key.
     */
    private static function publicPem(string $raw): string
    {
        return self::pem('PUBLIC KEY', (string) hex2bin(self::SPKI_PREFIX) . $raw);
    }

    /**
     * OpenSSL's handle of a private key, from its scalar and its public key.
     *
     * @throws CryptoUnavailable When the key is malformed.
     */
    private static function privateKey(string $privateKey, string $publicKey): OpenSSLAsymmetricKey
    {
        if (self::SCALAR_BYTES !== strlen($privateKey) || self::PUBLIC_KEY_BYTES !== strlen($publicKey)) {
            throw CryptoUnavailable::encryptionFailed();
        }
        $der = (string) hex2bin(self::SEC1_PREFIX) . $privateKey . (string) hex2bin(self::SEC1_MIDDLE) . $publicKey;
        $key = openssl_pkey_get_private(self::pem('EC PRIVATE KEY', $der));
        if (false === $key) {
            self::clearErrors();
            throw CryptoUnavailable::encryptionFailed();
        }

        return $key;
    }

    /**
     * A DER structure in PEM armour.
     */
    private static function pem(string $label, string $der): string
    {
        return "-----BEGIN {$label}-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END {$label}-----\n";
    }

    /**
     * `r || s` from a DER ECDSA signature, or null when it is not one.
     */
    public static function derToRaw(string $der): ?string
    {
        $length = strlen($der);
        if ($length < 8 || "\x30" !== $der[0] || ord($der[1]) !== $length - 2) {
            return null;
        }
        $offset = 2;
        $parts = [];
        for ($i = 0; $i < 2; $i++) {
            if ($offset + 2 > $length || "\x02" !== $der[$offset]) {
                return null;
            }
            $size = ord($der[$offset + 1]);
            $integer = substr($der, $offset + 2, $size);
            if ($size < 1 || strlen($integer) !== $size) {
                return null;
            }
            $integer = ltrim($integer, "\x00");
            if (strlen($integer) > self::SCALAR_BYTES) {
                return null;
            }
            $parts[] = self::pad($integer);
            $offset += 2 + $size;
        }

        return $offset === $length ? $parts[0] . $parts[1] : null;
    }

    /**
     * The DER ECDSA signature of `r || s`.
     */
    public static function rawToDer(string $raw): string
    {
        $der = '';
        foreach (str_split($raw, self::SCALAR_BYTES) as $integer) {
            $integer = ltrim($integer, "\x00");
            // A leading bit set would read as a negative number: DER adds a zero byte.
            if ('' === $integer || ord($integer[0]) >= 0x80) {
                $integer = "\x00" . $integer;
            }
            $der .= "\x02" . chr(strlen($integer)) . $integer;
        }

        return "\x30" . chr(strlen($der)) . $der;
    }

    /**
     * A number left-padded with zero bytes to 32.
     */
    private static function pad(string $bytes): string
    {
        return str_pad($bytes, self::SCALAR_BYTES, "\x00", STR_PAD_LEFT);
    }

    /**
     * @throws CryptoUnavailable When the OpenSSL extension is not loaded.
     */
    private static function requireOpenSsl(): void
    {
        if (!function_exists('openssl_pkey_derive')) {
            throw CryptoUnavailable::missingExtension();
        }
    }

    /**
     * Drains OpenSSL's error queue, which would otherwise surface in the next, unrelated openssl_error_string() call.
     */
    private static function clearErrors(): void
    {
        while (false !== openssl_error_string()) {
            // Nothing to do: reading an error removes it from the queue.
        }
    }
}
