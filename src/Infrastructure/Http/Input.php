<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http;

use WP_REST_Request;

/**
 * Reads request input the way the original's Express controllers saw it, so validation answers the same.
 *
 * Routes declare no WordPress `args`: WordPress would validate them before the permission callback and answer in
 * its own error format, ahead of the tenant header, rate limit and authentication checks the original runs first.
 * Controllers validate in their callbacks with these helpers instead.
 */
final class Input
{
    /**
     * Ids as `mongoose.Types.ObjectId.isValid()` accepts them from this widget: 24 hexadecimal characters of either
     * case (specs/public-api.md §2.9; the 12-character case never occurs).
     */
    private const OBJECT_ID = '/^[0-9a-fA-F]{24}$/D';

    /**
     * The id in canonical lowercase, or null when the value is not an id. Lowercase matters: stored ids are compared
     * byte for byte, while MongoDB parsed either case.
     */
    public static function objectId(mixed $value): ?string
    {
        return is_string($value) && 1 === preg_match(self::OBJECT_ID, $value) ? strtolower($value) : null;
    }

    /**
     * A keyset cursor (`lastCommentId`): an invalid value is ignored, which returns the first page, as the original
     * did (specs/public-api.md §4.1).
     */
    public static function cursor(mixed $value): ?string
    {
        return self::objectId($value);
    }

    /**
     * Whether a query flag is on: only the exact string `true` counts (`includeLast === 'true'`).
     */
    public static function flag(mixed $value): bool
    {
        return 'true' === $value;
    }

    /**
     * A text value, or null for anything else. Express hands repeated or bracketed query keys to controllers as
     * arrays; they never pass a string check there either.
     */
    public static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * A path parameter of the matched route (always one segment, specs/public-api.md §2.1).
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public static function path(WP_REST_Request $request, string $name): string
    {
        $params = $request->get_url_params();

        return isset($params[$name]) && is_string($params[$name]) ? $params[$name] : '';
    }

    /**
     * A query parameter as text, or null when it is missing or not text.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public static function query(WP_REST_Request $request, string $name): ?string
    {
        $params = $request->get_query_params();

        return self::text($params[$name] ?? null);
    }

    /**
     * The JSON body as an object's fields, or an empty list when there is no JSON object (Express's `req.body`
     * defaults to `{}`).
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     * @return array<string, mixed>
     */
    public static function body(WP_REST_Request $request): array
    {
        $body = $request->get_json_params();
        // No JSON (null at run time) or a JSON array: either way the original controllers saw no fields.
        if (!$body || array_keys($body) === range(0, count($body) - 1)) {
            return [];
        }
        $fields = [];
        foreach ($body as $name => $value) {
            $fields[(string) $name] = $value;
        }

        return $fields;
    }
}
