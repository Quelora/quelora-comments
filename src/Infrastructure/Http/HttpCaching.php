<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http;

use WP_REST_Response;

/**
 * HTTP caching headers of decision D70, so browsers, CDNs and reverse proxies can absorb guest traffic, also on
 * sites without a persistent object cache.
 *
 * - Anonymous 200 answers of public reads: `Cache-Control: public, max-age=60` (the original's guest TTL), an
 *   `ETag`, and `304 Not Modified` when the client already holds that version. `Vary: Authorization` keeps a
 *   shared cache from serving the guest body to a request that carries a token.
 * - Any answer to an authenticated request: `Cache-Control: private, no-store`.
 *
 * The ETag is a hash of the body rather than of the version keys alone: the body also changes without a write
 * (smart ranking is computed at query time, settings change the post configuration), and without a persistent
 * object cache there are no shared version keys to hash.
 */
final class HttpCaching
{
    /**
     * Seconds a guest answer may be reused.
     */
    public const GUEST_MAX_AGE = 60;

    /**
     * The response with its caching headers, or a 304 replacing it.
     */
    public function apply(ApiRequest $request, Route $route, WP_REST_Response $response): WP_REST_Response
    {
        if (null !== $request->user) {
            $response->header('Cache-Control', 'private, no-store');

            return $response;
        }
        if (!$route->guestCache || 200 !== $response->get_status() || $response instanceof RawResponse) {
            return $response;
        }
        $headers = [
            'Cache-Control' => sprintf('public, max-age=%d', self::GUEST_MAX_AGE),
            'ETag' => self::etag($response->get_data()),
            'Vary' => 'Authorization',
        ];
        if (self::matches($request->wp->get_header('if-none-match'), $headers['ETag'])) {
            return new RawResponse('', 304, $headers);
        }
        foreach ($headers as $name => $value) {
            $response->header($name, $value);
        }

        return $response;
    }

    /**
     * A weak validator of the body: equal JSON, equal tag. Weak, because servers that compress the answer change
     * its bytes and would have to alter a strong one.
     *
     * @param mixed $data The response data.
     */
    private static function etag(mixed $data): string
    {
        return sprintf('W/"%s"', md5((string) wp_json_encode($data)));
    }

    /**
     * Whether an `If-None-Match` header names the tag (weak comparison, RFC 9110 §13.1.2).
     */
    private static function matches(?string $header, string $etag): bool
    {
        if (null === $header || '' === $header) {
            return false;
        }
        $opaque = static fn (string $tag): string => str_starts_with($tag, 'W/') ? substr($tag, 2) : $tag;
        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if ('*' === $candidate || $opaque($candidate) === $opaque($etag)) {
                return true;
            }
        }

        return false;
    }
}
