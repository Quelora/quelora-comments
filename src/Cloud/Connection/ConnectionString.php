<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Connection;

use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Settings\ClientId;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are codes, never output.

/**
 * The connection string an administrator pastes (decision D95, specs/cloud-mode.md §4.3), parsed.
 *
 * - Version 2, `quelora://<dashboard-api host>[:port]/<cid>?k=<keyId>.<secret>`: the dashboard API is
 *   `https://<host>[:port]`, the key signs every request.
 * - The older plugin's `URL:CID:SECRET`, split from the right on `:` as that plugin did: the secret is the cloud
 *   widget secret, and the URL is the dashboard API or, as the cloud dashboard prints it, the public API (the
 *   Connector tells them apart). It carries no site key.
 *
 * Nothing here calls the network.
 *
 * @immutable
 */
final class ConnectionString
{
    public const VERSION_2 = '2';

    public const LEGACY = 'legacy';

    private const V2_SCHEME = 'quelora://';

    /**
     * @param string       $version      VERSION_2 or LEGACY.
     * @param string       $cid          The site's `cid` in the cloud.
     * @param string       $url          Version 2: the dashboard API base URL; legacy: the string's URL, without a
     *                                   trailing slash.
     * @param SiteKey|null $siteKey      Version 2 only.
     * @param Secret       $widgetSecret Legacy only; the absent secret for version 2.
     */
    private function __construct(
        public string $version,
        public string $cid,
        public string $url,
        public ?SiteKey $siteKey,
        public Secret $widgetSecret
    ) {
    }

    /**
     * Parses a connection string.
     *
     * @param string $value     What the administrator pasted.
     * @param bool   $allowHttp Whether a legacy URL may use `http` (development environments only).
     * @throws InvalidConnectionString When the string cannot be used.
     */
    public static function parse(string $value, bool $allowHttp): self
    {
        $value = trim($value);
        if ('' === $value) {
            throw InvalidConnectionString::because(InvalidConnectionString::EMPTY);
        }
        if (0 === stripos($value, self::V2_SCHEME)) {
            return self::version2($value);
        }

        return self::legacy($value, $allowHttp);
    }

    /**
     * Whether the string is version 2 and so carries a site key.
     */
    public function hasSiteKey(): bool
    {
        return null !== $this->siteKey;
    }

    /**
     * @throws InvalidConnectionString
     */
    private static function version2(string $value): self
    {
        $parts = wp_parse_url($value);
        if (
            !is_array($parts) || !isset($parts['host'], $parts['path'], $parts['query'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
        ) {
            throw InvalidConnectionString::because(InvalidConnectionString::FORMAT);
        }
        $host = strtolower($parts['host']);
        if (!self::isHost($host)) {
            throw InvalidConnectionString::because(InvalidConnectionString::URL);
        }
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $cid = strtoupper(trim($parts['path'], '/'));
        if (!ClientId::isValid($cid)) {
            throw InvalidConnectionString::because(InvalidConnectionString::CID);
        }
        parse_str($parts['query'], $query);
        $key = $query['k'] ?? null;
        if (!is_string($key) || 1 !== substr_count($key, '.')) {
            throw InvalidConnectionString::because(InvalidConnectionString::KEY);
        }
        [$keyId, $secret] = explode('.', $key);
        try {
            $siteKey = new SiteKey($keyId, Secret::of($secret));
        } catch (InvalidArgumentException) {
            throw InvalidConnectionString::because(InvalidConnectionString::KEY);
        }

        return new self(
            self::VERSION_2,
            $cid,
            'https://' . $host . (null === $port || 443 === $port ? '' : ':' . $port),
            $siteKey,
            Secret::none()
        );
    }

    /**
     * @throws InvalidConnectionString
     */
    private static function legacy(string $value, bool $allowHttp): self
    {
        $parts = explode(':', $value);
        if (count($parts) < 3) {
            throw InvalidConnectionString::because(InvalidConnectionString::FORMAT);
        }
        $secret = trim((string) array_pop($parts));
        $cid = strtoupper(trim((string) array_pop($parts)));
        $url = self::baseUrl(trim(implode(':', $parts)), $allowHttp);
        if (!ClientId::isValid($cid)) {
            throw InvalidConnectionString::because(InvalidConnectionString::CID);
        }
        if (null === $url) {
            throw InvalidConnectionString::because(InvalidConnectionString::URL);
        }
        if ('' === $secret || 1 === preg_match('/\s/', $secret)) {
            throw InvalidConnectionString::because(InvalidConnectionString::KEY);
        }

        return new self(self::LEGACY, $cid, $url, null, Secret::of($secret));
    }

    /**
     * A base URL the plugin may call: `https` (or `http` when allowed), a host, an optional port and path, no
     * credentials, query or fragment; returned without a trailing slash. Null when the value is not one.
     *
     * @param string $value     The URL.
     * @param bool   $allowHttp Whether `http` is accepted.
     */
    public static function baseUrl(string $value, bool $allowHttp): ?string
    {
        $parts = wp_parse_url($value);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if (('https' !== $scheme && !($allowHttp && 'http' === $scheme)) || !self::isHost(strtolower($parts['host']))) {
            return null;
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        $path = rtrim($parts['path'] ?? '', '/');
        $segments = '' === $path ? [] : explode('/', substr($path, 1));
        if (
            '' !== $path && (1 !== preg_match('#^(/[A-Za-z0-9._~-]+)+$#D', $path)
            || [] !== array_intersect($segments, ['.', '..']))
        ) {
            return null;
        }

        return $scheme . '://' . strtolower($parts['host']) . $port . $path;
    }

    /**
     * The cloud dashboard's address an integration config names (`dashboardUrl`, cloud item C3: the front end the
     * administrator opens, not the dashboard API), as a base URL; null when it names none or not a valid one.
     *
     * @param array<mixed> $config    The integration config's answer.
     * @param bool         $allowHttp Whether `http` is accepted.
     */
    public static function dashboardUrl(array $config, bool $allowHttp): ?string
    {
        $url = $config['dashboardUrl'] ?? null;

        return is_string($url) ? self::baseUrl($url, $allowHttp) : null;
    }

    /**
     * Whether a value is a host name or an IPv4 address.
     */
    private static function isHost(string $host): bool
    {
        return false !== filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && 1 === preg_match('/^[a-z0-9.-]+$/D', $host);
    }
}
