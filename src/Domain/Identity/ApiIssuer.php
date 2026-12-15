<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

/**
 * The `iss` and `aud` of local tokens: the site's public API base URL, the widget's `apiUrl`
 * (specs/widget-integration.md §7.3).
 *
 * The scheme is the one of the site address setting, not of the current request: the mint endpoint runs in
 * admin-ajax, where WordPress builds front-end URLs from the stored address, while API requests may arrive over
 * HTTPS on a site whose address says HTTP (behind a proxy). A per-request scheme would make tokens fail there.
 */
final class ApiIssuer
{
    /**
     * REST namespace of the public API.
     */
    public const REST_NAMESPACE = 'quelora/v1';

    /**
     * The API base URL, without a trailing slash.
     */
    public function url(): string
    {
        $scheme = wp_parse_url((string) get_option('home'), PHP_URL_SCHEME);

        return untrailingslashit(get_rest_url(null, self::REST_NAMESPACE, is_string($scheme) ? $scheme : 'rest'));
    }
}
