<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Captcha;

/**
 * The host names a captcha answer may name as the page its token was solved on (finding S-18, decision D132): the
 * hosts of the site's home and WordPress addresses, plus any the `quelora_comments_captcha_hostnames` filter adds (a
 * site served under more than one domain).
 */
final class CaptchaHosts
{
    /** The filter that changes the list. */
    public const FILTER = 'quelora_comments_captcha_hostnames';

    /**
     * The accepted host names, lowercase.
     *
     * @return list<string>
     */
    public static function current(): array
    {
        $hosts = [
            (string) wp_parse_url(home_url(), PHP_URL_HOST),
            (string) wp_parse_url(site_url(), PHP_URL_HOST),
        ];
        /**
         * Filters the host names a captcha answer may name (its `hostname`), for a site served under several domains.
         *
         * @param list<string> $hosts The hosts of the home and WordPress addresses.
         */
        return self::listed(apply_filters(self::FILTER, array_values(array_unique(array_filter($hosts)))));
    }

    /**
     * A filter's answer as host names: a callback may return anything, and only a list of strings counts.
     *
     * @return list<string>
     */
    private static function listed(mixed $filtered): array
    {
        return is_array($filtered) ? self::normalized($filtered) : [];
    }

    /**
     * Non-empty strings, trimmed and lowercase, once each.
     *
     * @param array<mixed> $hosts
     * @return list<string>
     */
    public static function normalized(array $hosts): array
    {
        $kept = [];
        foreach ($hosts as $host) {
            if (is_string($host) && '' !== trim($host)) {
                $kept[] = strtolower(trim($host));
            }
        }

        return array_values(array_unique($kept));
    }
}
