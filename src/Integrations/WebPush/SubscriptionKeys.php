<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\WebPush;

/**
 * The two keys of a browser push subscription (`PushSubscription.getKey()`), as the widget sends them: `p256dh`, the
 * browser's P-256 public key (65 bytes, a point on the curve), and `auth`, a 16-byte secret. The widget encodes them
 * in standard base64 (`btoa`); `PushSubscription.toJSON()` and other clients use base64url: both are read, with or
 * without padding.
 *
 * @immutable
 */
final class SubscriptionKeys
{
    /** Bytes of the `auth` secret. */
    public const AUTH_BYTES = 16;

    /**
     * @param string $p256dh The browser's public key, raw.
     * @param string $auth   The authentication secret, raw.
     */
    private function __construct(public string $p256dh, public string $auth)
    {
    }

    /**
     * The keys when both are well formed, else null.
     */
    public static function from(mixed $p256dh, mixed $auth): ?self
    {
        $public = is_string($p256dh) ? self::decode($p256dh) : null;
        $secret = is_string($auth) ? self::decode($auth) : null;
        if (
            null === $public || null === $secret || self::AUTH_BYTES !== strlen($secret)
            || !P256::isPublicKey($public)
        ) {
            return null;
        }

        return new self($public, $secret);
    }

    /**
     * The bytes of a base64 or base64url text, or null.
     */
    public static function decode(string $text): ?string
    {
        if ('' === $text || strlen($text) > 200 || 1 !== preg_match('/^[A-Za-z0-9+\/_-]+={0,2}$/D', $text)) {
            return null;
        }
        $bytes = base64_decode(strtr(rtrim($text, '='), '-_', '+/'), true);

        return false === $bytes || '' === $bytes ? null : $bytes;
    }
}
