<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http;

/**
 * The address rate limits count per client.
 *
 * Only `REMOTE_ADDR` is trusted: headers such as `X-Forwarded-For` or the widget's `X-IP` are set by the client and
 * would let anyone choose their own counter (specs/services.md §12, a change from the original's `trust proxy`). A
 * site behind a reverse proxy supplies the real address through the `quelora_comments_client_ip` filter (docs/faq.md
 * "Are requests rate limited?"); the status screen warns when a request arrives with a forwarding header and the
 * filter is not used (finding S-10).
 */
final class ClientIp
{
    /** The filter a site behind a trusted proxy names the visitor's address with. */
    public const FILTER = 'quelora_comments_client_ip';

    /**
     * Headers proxies and CDNs put the visitor's address in, by their `$_SERVER` key.
     */
    private const FORWARDING_HEADERS = [
        'HTTP_X_FORWARDED_FOR' => 'X-Forwarded-For',
        'HTTP_FORWARDED' => 'Forwarded',
        'HTTP_X_REAL_IP' => 'X-Real-IP',
        'HTTP_CF_CONNECTING_IP' => 'CF-Connecting-IP',
        'HTTP_TRUE_CLIENT_IP' => 'True-Client-IP',
        'HTTP_FASTLY_CLIENT_IP' => 'Fastly-Client-IP',
        'HTTP_X_CLIENT_IP' => 'X-Client-IP',
        'HTTP_X_CLUSTER_CLIENT_IP' => 'X-Cluster-Client-IP',
    ];

    /**
     * The forwarding headers a request carries (only their names: the values are the client's to choose).
     *
     * @param array<mixed> $server The named keys of the request's `$_SERVER` (requestForwardingHeaders()), or a test's.
     * @return list<string>
     */
    public static function forwardingHeaders(array $server): array
    {
        $present = [];
        foreach (self::FORWARDING_HEADERS as $key => $name) {
            if (isset($server[$key]) && is_string($server[$key]) && '' !== trim($server[$key])) {
                $present[] = $name;
            }
        }

        return $present;
    }

    /**
     * The forwarding headers the current request carries: forwardingHeaders() over the named keys of `$_SERVER`
     * only, never the whole array (WordPress.org: process only the input needed).
     *
     * @return list<string>
     */
    public static function requestForwardingHeaders(): array
    {
        $server = [];
        foreach (array_keys(self::FORWARDING_HEADERS) as $key) {
            if (isset($_SERVER[$key]) && is_string($_SERVER[$key])) {
                $server[$key] = sanitize_text_field(wp_unslash($_SERVER[$key]));
            }
        }

        return self::forwardingHeaders($server);
    }

    /**
     * Whether the site names the client's address with the filter.
     */
    public static function filtered(): bool
    {
        return false !== has_filter(self::FILTER);
    }

    /**
     * The client's address, or an empty string when the server does not provide one.
     */
    public static function current(): string
    {
        $remote = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
            ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']))
            : '';
        /**
         * Filters the client address used for rate limiting, for sites behind a trusted reverse proxy.
         *
         * @param string $address The connection's address (`REMOTE_ADDR`).
         */
        $address = apply_filters(self::FILTER, $remote);

        // A filter may return anything; only a valid address is used.
        return false !== filter_var($address, FILTER_VALIDATE_IP) ? $address : '';
    }
}
