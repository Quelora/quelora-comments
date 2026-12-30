<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Admin;

use Closure;
use WP_Error;
use WP_REST_Request;

/**
 * Who may call the admin API (specs/admin-api.md §0.2, decision D47): a logged-in user, with the REST nonce of the
 * wp-admin page, who has the route's capability.
 *
 * The nonce is required whatever authenticated the request, so the API answers the admin app only: cookie requests
 * without it are already anonymous for WordPress, and other credentials (application passwords) are refused.
 * Failures use WordPress's error shape, `{"code":"rest_forbidden","message":…,"data":{"status":401|403}}`.
 */
final class AdminAccess
{
    /** The REST namespace and base path of the admin API. */
    public const BASE = '/quelora/v1/admin';

    /** The nonce action of the REST API, as `wp_create_nonce('wp_rest')` in the bootstrap. */
    public const NONCE_ACTION = 'wp_rest';

    /**
     * Whether a REST route belongs to the admin API. WordPress matches routes without regard to case, so this does
     * too.
     */
    public static function covers(string $route): bool
    {
        $route = strtolower($route);

        return self::BASE === $route || str_starts_with($route, self::BASE . '/');
    }

    /**
     * The checks every admin request passes: a logged-in user (401) and a valid nonce (403).
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function authenticate(WP_REST_Request $request): bool|WP_Error
    {
        if (!is_user_logged_in()) {
            return $this->forbidden(401);
        }
        // Anything but a text counts as no nonce, which never verifies.
        $sent = $request->get_header('X-WP-Nonce') ?? $request->get_param('_wpnonce');
        $nonce = is_string($sent) ? sanitize_text_field($sent) : '';
        if (false === wp_verify_nonce($nonce, self::NONCE_ACTION)) {
            return $this->forbidden(403);
        }

        return true;
    }

    /**
     * The permission callback of a route: authenticate(), the route's capability and, for a route about one object,
     * the check of that object (403 for either).
     *
     * @param WP_REST_Request<array<string, mixed>>                        $request
     * @param (Closure(WP_REST_Request<array<string, mixed>>): bool)|null $allows The route's object check.
     */
    public function check(WP_REST_Request $request, string $capability, ?Closure $allows = null): bool|WP_Error
    {
        $authenticated = $this->authenticate($request);
        if (true !== $authenticated) {
            return $authenticated;
        }
        if (!current_user_can($capability)) {
            return $this->forbidden(403);
        }

        return null === $allows || true === $allows($request) ? true : $this->forbidden(403);
    }

    private function forbidden(int $status): WP_Error
    {
        return new WP_Error(
            'rest_forbidden',
            __('Sorry, you are not allowed to do that.', 'quelora-comments'),
            ['status' => $status]
        );
    }
}
