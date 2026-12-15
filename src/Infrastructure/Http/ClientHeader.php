<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http;

use Quelora\Comments\Infrastructure\Settings\ClientId;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The tenant header check of the original (`validateClientHeader`, specs/public-api.md §2.3), with one tenant per
 * site: the header must name this site's client id or the pseudo-cid `local`.
 *
 * It runs first on every route, so a missing header answers 400 before any 401 or 429.
 */
final class ClientHeader
{
    /** Shape B body of a request without the header. */
    public const MISSING = 'Header X-Client-Id is required';

    /** Shape B body of a request for another tenant. */
    public const UNKNOWN = 'Invalid client ID';

    /**
     * @param ClientId $clientId The site's client id.
     */
    public function __construct(private ClientId $clientId)
    {
    }

    /**
     * The original's error response, or null when the header names this site.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function check(WP_REST_Request $request): ?WP_REST_Response
    {
        // Header names are case-insensitive: the worker sends `X-Client-ID`, the config loader `X-Client-Id`.
        $value = $request->get_header('x-client-id');
        if (null === $value || '' === $value) {
            return ErrorResponse::error(400, self::MISSING);
        }

        return $this->clientId->accepts($value) ? null : ErrorResponse::error(403, self::UNKNOWN);
    }
}
