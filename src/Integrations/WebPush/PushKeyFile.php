<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\WebPush;

use Quelora\Comments\Domain\Identity\Base64Url;
use Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are fixed texts, never output.

/**
 * The push key file (decision D153): the site's VAPID pair as the administrator exports it from Settings → Push
 * notifications and imports it on a new server, a reinstall, another site of a network or after leaving Quelora
 * Cloud, so the browsers' subscriptions keep working.
 *
 * `{"format": "quelora-push-keys", "version": 1, "publicKey": "<base64url>", "privateKey": "<base64url>",
 * "createdAt": <unix>}`: the 65-byte uncompressed public point and the 32-byte private scalar, base64url without
 * padding, as the plugin stores them. The file holds a secret: whoever has it can sign as the site towards the push
 * services, so it is kept like a password. The private key is in this file only, never logged.
 */
final class PushKeyFile
{
    /** The `format` field. */
    public const FORMAT = 'quelora-push-keys';

    /** The `version` field this plugin writes and reads. */
    public const VERSION = 1;

    /**
     * The file's fields.
     *
     * @param string $privateKey The private scalar, raw.
     * @param string $publicKey  The uncompressed public key, raw.
     * @param int    $createdAt  When the pair was made (Unix time).
     * @return array{format: string, version: int, publicKey: string, privateKey: string, createdAt: int}
     */
    public static function contents(string $privateKey, string $publicKey, int $createdAt): array
    {
        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'publicKey' => Base64Url::encode($publicKey),
            'privateKey' => Base64Url::encode($privateKey),
            'createdAt' => $createdAt,
        ];
    }

    /**
     * Reads a file's fields: the format, the version, both keys strictly base64url, a private scalar of the curve, an
     * uncompressed point on the curve, and the public key derived from the private one. A `createdAt` that is not a
     * positive integer reads as null (unknown).
     *
     * @param array<string, mixed> $fields The JSON object.
     * @return array{string, string, int|null} [private scalar, public key, createdAt], raw.
     * @throws InvalidPushKeyFile When the file is refused (its reason() names why).
     * @throws CryptoUnavailable  When the OpenSSL extension is not loaded.
     */
    public static function read(array $fields): array
    {
        if (self::FORMAT !== ($fields['format'] ?? null)) {
            throw InvalidPushKeyFile::format();
        }
        if (self::VERSION !== ($fields['version'] ?? null)) {
            throw InvalidPushKeyFile::version();
        }
        $public = self::bytes($fields, 'publicKey');
        $private = self::bytes($fields, 'privateKey');
        if (!P256::isPrivateKey($private)) {
            throw InvalidPushKeyFile::privateKey();
        }
        if (!P256::isPublicKey($public)) {
            throw InvalidPushKeyFile::publicKey();
        }
        $derived = P256::publicKeyOf($private);
        if (null === $derived) {
            throw InvalidPushKeyFile::privateKey();
        }
        if (!hash_equals($derived, $public)) {
            throw InvalidPushKeyFile::mismatch();
        }
        $created = $fields['createdAt'] ?? null;

        return [$private, $public, is_int($created) && $created > 0 ? $created : null];
    }

    /**
     * A key field's bytes.
     *
     * @param array<string, mixed> $fields The JSON object.
     * @throws InvalidPushKeyFile When the field is not base64url text.
     */
    private static function bytes(array $fields, string $field): string
    {
        $value = $fields[$field] ?? null;
        $bytes = is_string($value) ? Base64Url::decode($value) : null;
        if (null === $bytes) {
            throw InvalidPushKeyFile::encoding($field);
        }

        return $bytes;
    }
}
