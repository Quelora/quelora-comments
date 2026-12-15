<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Access;

use Closure;
use Quelora\Comments\Infrastructure\Http\RouteRegistrar;
use WP_REST_Request;

/**
 * Cross-origin access to the plugin's REST namespace, `quelora/v1` (decision D140).
 *
 * WordPress core answers every REST request that carries an `Origin` header with that origin in
 * `Access-Control-Allow-Origin` and `Access-Control-Allow-Credentials: true` (`rest_send_cors_headers`), so any site
 * could read the comment API from its visitors' browsers. On this namespace only the site's own origins keep those
 * headers: the scheme, host and port of the home and site URLs, over http and https (a site served on both, or an
 * admin forced to https), plus the origins the `quelora_comments_allowed_origins` filter adds (a headless front end,
 * another domain of the site). For any other origin core's CORS headers are not sent at all, preflights included, so
 * the browser refuses the answer to the other site's script. Requests without an `Origin`, and same-origin pages
 * (the widget on the site, wp-admin, the admin app), are unaffected: browsers do not apply CORS to them.
 *
 * Other namespaces (core's own routes, other plugins) are left as core serves them. In cloud mode the widget talks to
 * the cloud, whose CORS is the cloud's; the site's namespace follows the same rule.
 */
final class CorsPolicy
{
    /** The filter that adds origins, as `scheme://host[:port]` strings. */
    public const FILTER = 'quelora_comments_allowed_origins';

    /** @var Closure(): list<string> */
    private Closure $siteUrls;

    /** @var Closure(list<string>): mixed */
    private Closure $extra;

    /**
     * @param Closure(): list<string>       $siteUrls The site's URLs (home_url(), site_url()).
     * @param Closure(list<string>): mixed  $extra    Receives the site's origins, returns the allowed origins (the
     *                                                filter in production).
     */
    public function __construct(Closure $siteUrls, Closure $extra)
    {
        $this->siteUrls = $siteUrls;
        $this->extra = $extra;
    }

    /**
     * The policy of this site, with the filter.
     */
    public static function forSite(): self
    {
        return new self(
            static fn (): array => [home_url(), site_url()],
            /**
             * @param list<string> $origins
             */
            static function (array $origins): mixed {
                /**
                 * Filters the origins allowed to read the `quelora/v1` REST API from a browser, with credentials.
                 *
                 * @param list<string> $origins `scheme://host[:port]`; by default the site's home and site URLs over
                 *                              http and https.
                 */
                return apply_filters(self::FILTER, $origins);
            }
        );
    }

    /**
     * Hooks the policy before core sends its CORS headers.
     */
    public function register(): void
    {
        add_filter('rest_pre_serve_request', [$this, 'beforeServe'], 9, 3);
    }

    /**
     * Removes the hook (tests build several APIs in one process).
     */
    public function unregister(): void
    {
        remove_filter('rest_pre_serve_request', [$this, 'beforeServe'], 9);
    }

    /**
     * `rest_pre_serve_request` at priority 9, before core's `rest_send_cors_headers` at 10: for a request of this
     * namespace from an origin that is not allowed, removes core's callback, so none of its CORS headers is sent.
     * One HTTP request serves one REST response, so removing it affects only this answer.
     *
     * @param mixed $served  Whether another callback served the request; returned unchanged.
     * @param mixed $result  The response (unused).
     * @param mixed $request The request.
     */
    public function beforeServe(mixed $served, mixed $result, mixed $request): mixed
    {
        unset($result);
        if (!$request instanceof WP_REST_Request || !self::covers($request->get_route())) {
            return $served;
        }
        $origin = get_http_origin();
        if ('' !== $origin && !$this->allows($origin)) {
            remove_filter('rest_pre_serve_request', 'rest_send_cors_headers', 10);
        }

        return $served;
    }

    /**
     * Whether a route is under the plugin's namespace. WordPress matches REST routes without regard to case
     * (`/QUELORA/v1/…` is served by the same route), so the comparison ignores case too (security review S-23).
     */
    public static function covers(string $route): bool
    {
        $base = '/' . RouteRegistrar::REST_NAMESPACE;
        $route = strtolower($route);

        return $base === $route || str_starts_with($route, $base . '/');
    }

    /**
     * Whether an `Origin` header value may read the API.
     */
    public function allows(string $origin): bool
    {
        $origin = self::normalize($origin);

        return null !== $origin && in_array($origin, $this->allowedOrigins(), true);
    }

    /**
     * The allowed origins, normalised: the site's, then the filter's.
     *
     * @return list<string>
     */
    public function allowedOrigins(): array
    {
        $own = [];
        foreach (($this->siteUrls)() as $url) {
            $parts = self::parts($url);
            if (null === $parts) {
                continue;
            }
            // The same host and port over the other scheme as well.
            [, $host, $port] = $parts;
            foreach (['https', 'http'] as $scheme) {
                $own[] = $scheme . '://' . $host . (null === $port ? '' : ':' . $port);
            }
        }
        $own = array_values(array_unique($own));
        $filtered = ($this->extra)($own);
        $allowed = [];
        foreach (is_array($filtered) ? $filtered : $own as $value) {
            $origin = is_string($value) ? self::normalize($value) : null;
            if (null !== $origin) {
                $allowed[] = $origin;
            }
        }

        return array_values(array_unique($allowed));
    }

    /**
     * The origin of a URL or `Origin` value: lowercase `scheme://host`, with the port only when it is not the
     * scheme's default; null for anything that is not an http or https URL with a host (`null`, `file://`).
     */
    public static function normalize(string $url): ?string
    {
        $parts = self::parts($url);
        if (null === $parts) {
            return null;
        }
        [$scheme, $host, $port] = $parts;
        $default = 'https' === $scheme ? 443 : 80;

        return $scheme . '://' . $host . (null === $port || $port === $default ? '' : ':' . $port);
    }

    /**
     * The lowercase scheme and host and the port of an http or https URL without credentials, or null.
     *
     * @return array{string, string, int|null}|null
     */
    private static function parts(string $url): ?array
    {
        $pattern = '#^(https?)://(\[[0-9a-f:.]+\]|[^/:?\#@\s\[\]]+)(?::(\d{1,5}))?(?:[/?\#].*)?$#Di';
        if (1 !== preg_match($pattern, trim($url), $match)) {
            return null;
        }
        // The port is the last group: PHP leaves it out of the match when it is absent.
        $port = isset($match[3]) ? (int) $match[3] : null;
        if (null !== $port && ($port < 1 || $port > 65535)) {
            return null;
        }

        return [strtolower($match[1]), strtolower($match[2]), $port];
    }
}
