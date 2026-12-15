<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Giphy;

/**
 * Query strings of Giphy URLs, handled like the original's `URL.searchParams` (`application/x-www-form-urlencoded`):
 * parameters are set over any the endpoint already has, and other parameters are kept as written. A fragment is
 * dropped, as `fetch()` never sends one.
 */
final class UpstreamUrl
{
    /**
     * The URL with each parameter set, replacing every parameter of the same name.
     *
     * @param array<string, string> $params
     */
    public static function with(string $url, array $params): string
    {
        [$base, $pairs] = self::split($url);
        $kept = self::keep($pairs, array_keys($params));
        $kept[] = http_build_query($params, '', '&', PHP_QUERY_RFC1738);

        return $base . '?' . implode('&', $kept);
    }

    /**
     * The URL without the parameter of that name; without a query string when none is left.
     */
    public static function without(string $url, string $name): string
    {
        [$base, $pairs] = self::split($url);
        if ([] === $pairs) {
            return $url;
        }
        $kept = self::keep($pairs, [$name]);

        return count($kept) === count($pairs) ? $url : $base . ([] === $kept ? '' : '?' . implode('&', $kept));
    }

    /**
     * Whether the URL is https with a host: a key in its query string travels encrypted.
     */
    public static function isHttps(string $url): bool
    {
        // Read without parse_url(), which WordPress.org asks plugins to replace with wp_parse_url(); this class
        // stays free of WordPress functions. WordPress validates the whole URL again before sending
        // (wp_safe_remote_get()).
        if (1 !== preg_match('#^https://([^/?\#]*)#i', $url, $match)) {
            return false;
        }
        $authority = $match[1];
        $at = strrpos($authority, '@');
        $host = false === $at ? $authority : substr($authority, $at + 1);

        return '' !== (string) preg_replace('/:[0-9]*$/D', '', $host);
    }

    /**
     * The URL before its query string, and the query string's raw `name=value` pairs.
     *
     * @return array{string, list<string>}
     */
    private static function split(string $url): array
    {
        $end = strcspn($url, '?#');
        $base = substr($url, 0, $end);
        if ('?' !== ($url[$end] ?? '')) {
            return [$base, []];
        }
        $rest = substr($url, $end + 1);
        $query = substr($rest, 0, strcspn($rest, '#'));
        $pairs = array_values(array_filter(explode('&', $query), static fn (string $pair): bool => '' !== $pair));

        return [$base, $pairs];
    }

    /**
     * The pairs whose decoded name is not one of $names.
     *
     * @param list<string> $pairs
     * @param list<string> $names
     * @return list<string>
     */
    private static function keep(array $pairs, array $names): array
    {
        return array_values(array_filter(
            $pairs,
            static fn (string $pair): bool => !in_array(urldecode(explode('=', $pair, 2)[0]), $names, true)
        ));
    }
}
