<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\WebPush;

use InvalidArgumentException;
use Quelora\Comments\Domain\Identity\Base64Url;
use Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are codes, never output.

/**
 * The `Authorization` header of a push request (RFC 8292, "VAPID"): `vapid t=<JWT>, k=<public key>`.
 *
 * The JWT is signed with ES256 by the site's VAPID private key, `{"typ":"JWT","alg":"ES256"}` over
 * `{"aud": <origin of the push service>, "exp": <now + 12 hours>, "sub": <contact>}`. The push service checks the
 * signature with `k`, the public key the browser subscribed with, so only the site can send to its subscriptions.
 * RFC 8292 caps `exp` at 24 hours; 12 hours leaves room for a server clock that runs ahead.
 */
final class VapidToken
{
    /** Lifetime of a token in seconds. */
    public const TTL = 43_200;

    /**
     * @param string $privateKey The site's VAPID private scalar.
     * @param string $publicKey  The site's VAPID public key.
     * @param string $subject    The contact the push services may use (`https:` or `mailto:` URI).
     */
    public function __construct(private string $privateKey, private string $publicKey, private string $subject)
    {
    }

    /**
     * The header value for a request to `$endpoint` at Unix time `$now`.
     *
     * @throws InvalidArgumentException When the endpoint has no origin.
     * @throws CryptoUnavailable        When OpenSSL fails.
     */
    public function header(string $endpoint, int $now): string
    {
        return 'vapid t=' . $this->jwt(self::audience($endpoint), $now) . ', k=' . Base64Url::encode($this->publicKey);
    }

    /**
     * The signed token.
     *
     * @throws CryptoUnavailable When OpenSSL fails.
     */
    public function jwt(string $audience, int $now): string
    {
        $header = Base64Url::encode((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = Base64Url::encode((string) json_encode([
            'aud' => $audience,
            'exp' => $now + self::TTL,
            'sub' => $this->subject,
        ], JSON_UNESCAPED_SLASHES));
        $input = $header . '.' . $claims;

        return $input . '.' . Base64Url::encode(P256::sign($input, $this->privateKey, $this->publicKey));
    }

    /**
     * The origin of a push endpoint (`scheme://host[:port]`), the token's audience.
     *
     * @throws InvalidArgumentException When the endpoint has no scheme or host.
     */
    public static function audience(string $endpoint): string
    {
        $parts = wp_parse_url($endpoint);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new InvalidArgumentException('The endpoint has no origin.');
        }
        $origin = strtolower($parts['scheme']) . '://' . strtolower($parts['host']);

        return isset($parts['port']) ? $origin . ':' . $parts['port'] : $origin;
    }
}
