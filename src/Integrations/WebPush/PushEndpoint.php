<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\WebPush;

use Closure;

/**
 * Checks the push endpoint a browser subscription names before the site stores it and, later, POSTs to it.
 *
 * The endpoint comes from a member's browser, so it is untrusted input that decides where the site's server sends
 * requests (server-side request forgery). Only the push services of the browsers are accepted (an allow-list,
 * SERVICES): Google's `fcm.googleapis.com` (Chrome, Edge on Android, Opera, Samsung Internet, Brave), Mozilla's
 * `updates.push.services.mozilla.com` and `*.push.services.mozilla.com` (Firefox), Apple's `*.push.apple.com`
 * (Safari) and Microsoft's `*.notify.windows.com` and `*.wns.windows.com` (Edge on Windows). The
 * `quelora_comments_push_services` filter adds hosts (`push.example.com`, or `*.example.com` for its subdomains) for a
 * browser whose service is missing. Nothing else is called, so addresses inside the server's network (private,
 * link-local such as 169.254.169.254, carrier-grade NAT, internal IPv6, names that resolve or rebind to them) are out
 * of reach whatever a member sends.
 *
 * On top of the allow-list, as a second line for hosts a filter adds:
 *
 * - only `https`, on the default port or 443, with no user name or password, at most 2048 characters, no whitespace
 *   or control character;
 * - a host name of letters, digits, hyphens and dots with at least one dot; no IP address literal at all (v4, v6
 *   or the decimal and hexadecimal spellings some resolvers accept);
 * - no `localhost` and no name under the suffixes of local and private networks (`.localhost`, `.local`,
 *   `.internal`, `.lan`, `.home.arpa`, `.intranet`, `.corp`, `.private`, `.localdomain`);
 * - not the site's own host.
 *
 * The transport also sends through `reject_unsafe_urls` and follows no redirect (PushTransport).
 */
final class PushEndpoint
{
    /** Longest endpoint stored. */
    public const MAX_LENGTH = 2048;

    /** The filter that adds push service hosts. */
    public const FILTER = 'quelora_comments_push_services';

    /**
     * The browsers' push services: a host, or `*.` and a domain for its subdomains (not the domain itself).
     *
     * @var list<string>
     */
    public const SERVICES = [
        'fcm.googleapis.com',
        'updates.push.services.mozilla.com',
        '*.push.services.mozilla.com',
        '*.push.apple.com',
        '*.notify.windows.com',
        '*.wns.windows.com',
    ];

    /**
     * Suffixes of names that belong to local or private networks.
     *
     * @var list<string>
     */
    private const PRIVATE_SUFFIXES = ['localhost', 'local', 'internal', 'lan', 'home.arpa', 'intranet', 'corp',
        'private', 'localdomain'];

    /** @var list<string>|null */
    private ?array $services = null;

    /** @var Closure(): mixed What gives the extra hosts: a filter's value, so not trusted to be a list of strings. */
    private Closure $extra;

    /**
     * @param string|null                     $siteHost The site's own host, refused as an endpoint; null when unknown.
     * @param list<string>|Closure(): mixed   $extra    Push service hosts accepted besides SERVICES, or what gives
     *                                                  them when first needed (the filter's, in forSite()).
     */
    public function __construct(private ?string $siteHost = null, array|Closure $extra = [])
    {
        $this->extra = $extra instanceof Closure ? $extra : static fn (): array => $extra;
    }

    /**
     * The check for this site: its host refused, the filter's hosts added (read when an endpoint is first checked,
     * so a filter added after the routes are built still counts).
     *
     * @param string|null $siteHost The site's own host.
     */
    public static function forSite(?string $siteHost): self
    {
        return new self(
            $siteHost,
            /**
             * Filters the push service hosts the site may send Web Push notifications to, besides the browsers' own
             * (PushEndpoint::SERVICES).
             *
             * @param list<string> $hosts Host names, or `*.` and a domain for its subdomains.
             */
            static fn (): mixed => apply_filters(self::FILTER, [])
        );
    }

    /**
     * The accepted services: SERVICES and the valid extra hosts.
     *
     * @return list<string>
     */
    private function services(): array
    {
        if (null === $this->services) {
            $services = self::SERVICES;
            $extra = ($this->extra)();
            foreach (is_array($extra) ? $extra : [] as $host) {
                $host = is_string($host) ? strtolower(trim($host)) : '';
                if (1 === preg_match('/^(\*\.)?[a-z0-9.-]+$/D', $host)) {
                    $services[] = $host;
                }
            }
            $this->services = $services;
        }

        return $this->services;
    }

    /**
     * Whether the site may store and call this endpoint.
     */
    public function accepts(string $endpoint): bool
    {
        $length = strlen($endpoint);
        if (0 === $length || $length > self::MAX_LENGTH || 1 === preg_match('/[\x00-\x20\x7f-\xff]/', $endpoint)) {
            return false;
        }
        $parts = wp_parse_url($endpoint);
        if (
            !is_array($parts) || 'https' !== strtolower($parts['scheme'] ?? '') || !isset($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && 443 !== $parts['port'])
        ) {
            return false;
        }

        return $this->hostAccepted(strtolower(rtrim($parts['host'], '.')));
    }

    /**
     * Whether a lower-cased host name is a public name other than the site's.
     */
    private function hostAccepted(string $host): bool
    {
        if (
            '' === $host || strlen($host) > 253 || !str_contains($host, '.')
            || 1 !== preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/D', $host)
        ) {
            // Also refuses IPv6 literals (`[::1]`), which carry brackets and colons.
            return false;
        }
        // Every label numeric (or a hexadecimal number) reads as an IPv4 address to some resolvers.
        $labels = explode('.', $host);
        $last = (string) end($labels);
        if (1 === preg_match('/^(0x[0-9a-f]*|[0-9]+)$/D', $last)) {
            return false;
        }
        foreach (self::PRIVATE_SUFFIXES as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                return false;
            }
        }

        return (null === $this->siteHost || strtolower($this->siteHost) !== $host) && $this->isService($host);
    }

    /**
     * Whether a host is one of the push services.
     */
    private function isService(string $host): bool
    {
        foreach ($this->services() as $service) {
            if (str_starts_with($service, '*.')) {
                if (str_ends_with($host, substr($service, 1)) && strlen($host) > strlen($service) - 1) {
                    return true;
                }
            } elseif ($host === $service) {
                return true;
            }
        }

        return false;
    }
}
