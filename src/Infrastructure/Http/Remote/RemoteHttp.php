<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Remote;

/**
 * Outbound HTTP to a service the site's administrator configured (a toxicity, moderation or captcha provider, Giphy).
 * Production goes through WordPress's HTTP API (WordPressRemoteHttp); unit tests inject recorded answers, so no test
 * reaches the network.
 */
interface RemoteHttp
{
    /**
     * Sends a JSON body with POST and returns the answer, whatever its status.
     *
     * @param string                $url     The endpoint, query included.
     * @param array<string, string> $headers Request headers; `Content-Type: application/json` is always sent.
     * @param array<mixed>          $body    Encoded as JSON.
     * @param float                 $timeout Seconds to wait for the whole answer.
     * @throws RemoteFailure When no answer arrived (timeout, connection refused, DNS failure).
     */
    public function postJson(string $url, array $headers, array $body, float $timeout): RemoteResponse;

    /**
     * Sends form fields with POST (`application/x-www-form-urlencoded`) and returns the answer, whatever its status.
     *
     * @param string                $url     The endpoint.
     * @param array<string, string> $fields  The form fields.
     * @param float                 $timeout Seconds to wait for the whole answer.
     * @throws RemoteFailure When no answer arrived (timeout, connection refused, DNS failure).
     */
    public function postForm(string $url, array $fields, float $timeout): RemoteResponse;

    /**
     * Sends a GET and returns the answer, whatever its status.
     *
     * The URL must name a public host: an address on the loopback, private or link-local ranges, or a port other
     * than 80, 443 and 8080, is refused as a failure (WordPress's `wp_http_validate_url()` rules, which the
     * `http_request_host_is_external` filter can relax). No redirect is followed: a 3xx comes back as the answer, so
     * a query string that carries a key never reaches another host.
     *
     * @param string                $url     The endpoint, query included.
     * @param array<string, string> $headers Request headers; a `User-Agent` replaces WordPress's, which names the site.
     * @param float                 $timeout Seconds to wait for the whole answer.
     * @throws RemoteFailure When no answer arrived (timeout, connection refused, DNS failure, refused URL).
     */
    public function get(string $url, array $headers, float $timeout): RemoteResponse;

    /**
     * Sends a request with any method and returns the answer, with its headers, whatever its status.
     *
     * Used for a service whose URL the administrator gave as one connection (Quelora Cloud). No redirect is followed,
     * so an `Authorization` header never reaches another host. With `$publicOnly`, the URL must pass WordPress's
     * `wp_http_validate_url()` rules as in get().
     *
     * @param string                $method     GET, POST, PUT, PATCH, DELETE or OPTIONS.
     * @param string                $url        The endpoint, query included.
     * @param array<string, string> $headers    Request headers.
     * @param string|null           $body       The body as sent; null for none.
     * @param float                 $timeout    Seconds to wait for the whole answer.
     * @param bool                  $publicOnly Whether loopback, private and link-local hosts and unusual ports are
     *                                          refused.
     * @throws RemoteFailure When no answer arrived (timeout, connection refused, DNS failure, TLS failure, refused
     *                       URL).
     */
    public function request(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        float $timeout,
        bool $publicOnly
    ): RemoteResponse;
}
