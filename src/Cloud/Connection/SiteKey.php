<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Connection;

use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Crypto\Secret;

/**
 * A Quelora Cloud site key (cloud item C1, decision D94): the key's public id and its secret. The secret signs each
 * request's token (CloudSigner) and never travels; the id is sent as the token's `kid`.
 *
 * The secret is the base64url text of the connection string, used as text for the HMAC (as `jsonwebtoken` uses a
 * string secret), never its decoded bytes.
 *
 * @immutable
 */
final class SiteKey
{
    /** The key id's format (specs/cloud-mode.md §4.3). */
    private const KEY_ID = '/^[A-Za-z0-9_-]{8,64}$/D';

    /** The secret's alphabet: base64url without padding. */
    private const SECRET = '/^[A-Za-z0-9_-]+$/D';

    /** Bytes the secret carries at least, decoded. */
    private const MIN_SECRET_BYTES = 32;

    /**
     * @throws InvalidArgumentException When the id or the secret is malformed.
     */
    public function __construct(public string $keyId, public Secret $secret)
    {
        if (!self::isKeyId($keyId) || !self::isSecret($secret->reveal())) {
            throw new InvalidArgumentException('Malformed site key.');
        }
    }

    /**
     * Whether a value has the key id format.
     */
    public static function isKeyId(string $value): bool
    {
        return 1 === preg_match(self::KEY_ID, $value);
    }

    /**
     * Whether a value is a base64url secret of at least 32 bytes.
     */
    public static function isSecret(string $value): bool
    {
        if (1 !== preg_match(self::SECRET, $value) || 1 === strlen($value) % 4) {
            return false;
        }
        $bytes = base64_decode(strtr($value, '-_', '+/'), true);

        return false !== $bytes && strlen($bytes) >= self::MIN_SECRET_BYTES;
    }
}
