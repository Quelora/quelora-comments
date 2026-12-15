<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Packs;

use Closure;
use CurlHandle;
use Quelora\Comments\Infrastructure\Http\PublicAddress;
use WP_Http;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON and to WP-CLI, never as HTML.

/**
 * Downloads a pack from an address the administrator gave (specs/gamification.md §6.13, §7.3) into the import's
 * protected folder: `https` only, through wp_safe_remote_get() (no private, loopback or reserved host, the ports
 * WordPress allows), streamed to the file rather than kept in memory, stopped once it passes the pack size limit, and
 * within a timeout. Redirects are followed here, at most five, each new address checked by the same rules, so a
 * public `https` address cannot send the site to `http` or to its own network.
 *
 * Before each request the host is resolved here and every address it has must be public (PublicAddress, which also
 * refuses link-local, shared, unique local and the other ranges WordPress lets through). With the cURL transport the
 * request then connects to the address checked (`CURLOPT_RESOLVE`), so a DNS answer that changes between the check
 * and the connection (DNS rebinding) cannot point it elsewhere; other transports resolve again, and WordPress's own
 * check of the host runs again there.
 */
final class PackDownload
{
    /** Seconds a download may take. */
    public const TIMEOUT = 120;

    /** Redirects followed. */
    private const REDIRECTS = 5;

    /** @var Closure(string, array<string, mixed>): mixed */
    private Closure $get;

    /** @var Closure(string): list<string> */
    private Closure $resolve;

    /**
     * @param (Closure(string, array<string, mixed>): mixed)|null $get     wp_safe_remote_get(); the tests' double.
     * @param (Closure(string): list<string>)|null                $resolve addressesOf(); the tests' double.
     */
    public function __construct(?Closure $get = null, ?Closure $resolve = null)
    {
        $this->get = $get ?? static fn (string $url, array $args): mixed => wp_safe_remote_get($url, $args);
        $this->resolve = $resolve ?? static fn (string $host): array => self::addressesOf($host);
    }

    /**
     * Whether an address may be downloaded from: `https`, a host, no credentials, a public host (an IP address
     * must be a public one; a name is resolved when the download runs).
     */
    public static function acceptable(string $url): bool
    {
        if ('' === $url || strlen($url) > 2048) {
            return false;
        }
        $parts = wp_parse_url($url);
        if (
            !is_array($parts) || 'https' !== strtolower((string) ($parts['scheme'] ?? ''))
            || '' === (string) ($parts['host'] ?? '') || isset($parts['user']) || isset($parts['pass'])
        ) {
            return false;
        }
        $host = trim((string) $parts['host'], '[]');
        if (false !== filter_var($host, FILTER_VALIDATE_IP) && !PublicAddress::is($host)) {
            return false;
        }

        return false !== wp_http_validate_url($url);
    }

    /**
     * The addresses of a host (its A and AAAA records), or the address itself for an IP address; `[]` when it does
     * not resolve.
     *
     * @return list<string>
     */
    public static function addressesOf(string $host): array
    {
        $host = trim($host, '[]');
        if (false !== filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }
        $found = gethostbynamel($host);
        $addresses = is_array($found) ? $found : [];
        // checkdnsrr() first: dns_get_record() warns when the lookup fails.
        if (checkdnsrr($host, 'AAAA')) {
            $records = dns_get_record($host, DNS_AAAA);
            foreach (is_array($records) ? $records : [] as $record) {
                if (is_string($record['ipv6'] ?? null)) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_unique($addresses));
    }

    /**
     * Downloads the address into a file.
     *
     * @throws PackRefused INVALID_URL, DOWNLOAD_FAILED, PACK_TOO_LARGE.
     */
    public function fetch(string $url, string $target, int $maxBytes): void
    {
        for ($hop = 0; $hop <= self::REDIRECTS; ++$hop) {
            if (!self::acceptable($url)) {
                throw PackRefused::because(PackRefused::INVALID_URL);
            }
            $addresses = ($this->resolve)((string) wp_parse_url($url, PHP_URL_HOST));
            if ([] === $addresses) {
                throw PackRefused::because(PackRefused::DOWNLOAD_FAILED);
            }
            foreach ($addresses as $address) {
                if (!PublicAddress::is($address)) {
                    throw PackRefused::because(PackRefused::INVALID_URL);
                }
            }
            $pin = self::pin($url, $addresses);
            if (null !== $pin) {
                add_action('http_api_curl', $pin, 10, 3);
            }
            try {
                $response = ($this->get)($url, [
                    'timeout' => self::TIMEOUT,
                    'redirection' => 0,
                    'stream' => true,
                    'filename' => $target,
                    'limit_response_size' => $maxBytes + 1,
                    'headers' => ['Accept' => 'application/gzip, application/x-tar, application/octet-stream, */*'],
                ]);
            } finally {
                if (null !== $pin) {
                    remove_action('http_api_curl', $pin, 10);
                }
            }
            if (is_wp_error($response) || !is_array($response)) {
                throw PackRefused::because(PackRefused::DOWNLOAD_FAILED);
            }
            $status = (int) wp_remote_retrieve_response_code($response);
            $location = wp_remote_retrieve_header($response, 'location');
            if ($status >= 300 && $status < 400 && is_string($location) && '' !== $location) {
                $url = WP_Http::make_absolute_url($location, $url);
                continue;
            }
            if (200 !== $status) {
                throw PackRefused::because(PackRefused::DOWNLOAD_FAILED);
            }
            clearstatcache(true, $target);
            $size = is_file($target) ? filesize($target) : false;
            if (false === $size || 0 === $size) {
                throw PackRefused::because(PackRefused::DOWNLOAD_FAILED);
            }
            if ($size > $maxBytes) {
                throw PackRefused::because(PackRefused::PACK_TOO_LARGE);
            }

            return;
        }
        throw PackRefused::because(PackRefused::DOWNLOAD_FAILED);
    }

    /**
     * The `http_api_curl` action that makes cURL connect to a checked address of the host instead of resolving it
     * again (an IPv4 address when the host has one); null for an IP address, which needs no lookup.
     *
     * @param non-empty-list<string> $addresses
     * @return (Closure(mixed, mixed=, mixed=): void)|null
     */
    private static function pin(string $url, array $addresses): ?Closure
    {
        $host = strtolower(trim((string) wp_parse_url($url, PHP_URL_HOST), '[]'));
        if (false !== filter_var($host, FILTER_VALIDATE_IP)) {
            return null;
        }
        $ipv4 = array_values(array_filter(
            $addresses,
            static fn (string $address): bool => false !== filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        ));
        $address = $ipv4[0] ?? '[' . $addresses[0] . ']';
        $port = wp_parse_url($url, PHP_URL_PORT);
        $entry = $host . ':' . (is_int($port) ? $port : 443) . ':' . $address;

        return static function (mixed $handle, mixed $args = null, mixed $requestUrl = null) use ($host, $entry): void {
            if (
                $handle instanceof CurlHandle && is_string($requestUrl)
                && strtolower((string) wp_parse_url($requestUrl, PHP_URL_HOST)) === $host
            ) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- WordPress's handle, http_api_curl.
                curl_setopt($handle, CURLOPT_RESOLVE, [$entry]);
            }
        };
    }
}
