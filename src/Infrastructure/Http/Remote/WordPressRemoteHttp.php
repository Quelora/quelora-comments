<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Remote;

use WP_Error;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are logged, never output.

/**
 * RemoteHttp through WordPress's HTTP API (`wp_remote_post`, `wp_safe_remote_get`, `wp_remote_request`), so the
 * site's proxy settings and the `pre_http_request` filter apply. Each call carries its own timeout; the body read is
 * capped, since a provider's answer is a few hundred bytes and a page of Giphy results a few hundred kilobytes.
 */
final class WordPressRemoteHttp implements RemoteHttp
{
    /** Bytes of a POST answer read at most. */
    private const MAX_BODY_BYTES = 1048576;

    /** Bytes of a GET answer read at most: a page of 40 Giphy results with every rendition. */
    private const MAX_GET_BODY_BYTES = 4194304;

    /**
     * {@inheritDoc}
     */
    public function postJson(string $url, array $headers, array $body, float $timeout): RemoteResponse
    {
        $encoded = wp_json_encode($body);
        if (false === $encoded) {
            throw new RemoteFailure('The request body cannot be encoded as JSON.');
        }

        return $this->post($url, [
            'timeout' => $timeout,
            'headers' => ['Content-Type' => 'application/json'] + $headers,
            'body' => $encoded,
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function postForm(string $url, array $fields, float $timeout): RemoteResponse
    {
        return $this->post($url, [
            'timeout' => $timeout,
            'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
            'body' => http_build_query($fields, '', '&'),
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function get(string $url, array $headers, float $timeout): RemoteResponse
    {
        // `wp_safe_remote_get` sets `reject_unsafe_urls`: private hosts and redirects to them are refused.
        $args = [
            'timeout' => $timeout,
            'headers' => $headers,
            'redirection' => 0,
            'limit_response_size' => self::MAX_GET_BODY_BYTES,
        ];
        // A caller's User-Agent replaces WordPress's, which names the site's address (`WordPress/x.y; <home URL>`):
        // the HTTP API sends its `user-agent` argument, not a header of that name, on every transport.
        if (isset($headers['User-Agent'])) {
            $args['user-agent'] = $headers['User-Agent'];
            unset($args['headers']['User-Agent']);
        }
        $response = wp_safe_remote_get($url, $args);

        return self::answer($response);
    }

    /**
     * {@inheritDoc}
     */
    public function request(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        float $timeout,
        bool $publicOnly
    ): RemoteResponse {
        $args = [
            'method' => $method,
            'timeout' => $timeout,
            'headers' => $headers,
            'redirection' => 0,
            'reject_unsafe_urls' => $publicOnly,
            'limit_response_size' => self::MAX_GET_BODY_BYTES,
        ];
        if (null !== $body) {
            $args['body'] = $body;
        }
        $response = wp_remote_request($url, $args);
        // Throws on a transport failure, so only an answered request reaches the headers below.
        $answer = self::answer($response);
        if (!is_array($response)) {
            return $answer;
        }

        return new RemoteResponse($answer->status, $answer->body, self::headers($response));
    }

    /**
     * The response headers as name => value; a repeated header's values are joined with `, ` (RFC 9110 §5.3).
     *
     * @param array<string, mixed> $response What the HTTP API returned.
     * @return array<string, string>
     */
    private static function headers(array $response): array
    {
        $raw = wp_remote_retrieve_headers($response);
        $raw = is_array($raw) ? $raw : $raw->getAll();
        $headers = [];
        foreach ($raw as $name => $value) {
            $headers[strtolower((string) $name)] = is_array($value)
                ? implode(', ', array_map('strval', $value))
                : (string) $value;
        }

        return $headers;
    }

    /**
     * Sends the request with a capped body read.
     *
     * @param array<string, mixed> $args The arguments of `wp_remote_post`.
     * @throws RemoteFailure When no answer arrived.
     */
    private function post(string $url, array $args): RemoteResponse
    {
        return self::answer(wp_remote_post($url, $args + ['limit_response_size' => self::MAX_BODY_BYTES]));
    }

    /**
     * The answer, or the transport failure.
     *
     * @param array<string, mixed>|WP_Error $response What the HTTP API returned.
     * @throws RemoteFailure When no answer arrived.
     */
    private static function answer(array|WP_Error $response): RemoteResponse
    {
        if (is_wp_error($response)) {
            // The WP_Error code (`http_request_failed`) and cURL's message, which names neither the query nor headers.
            throw new RemoteFailure(sprintf('%s: %s', $response->get_error_code(), $response->get_error_message()));
        }

        return new RemoteResponse(
            (int) wp_remote_retrieve_response_code($response),
            (string) wp_remote_retrieve_body($response)
        );
    }
}
