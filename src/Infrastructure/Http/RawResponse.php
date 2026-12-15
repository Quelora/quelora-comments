<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http;

use WP_REST_Response;

/**
 * A response whose body is sent as is instead of JSON: the original's plain-text errors (shape D of
 * specs/public-api.md §2.7, such as the rate limiters' 429) and bodiless answers such as 304.
 *
 * The data of the response is the body string, so in-process callers (rest_do_request) see the text too;
 * ResponseEmitter writes it unencoded when WordPress serves the request.
 */
final class RawResponse extends WP_REST_Response
{
    /**
     * @param string                $body    Exact bytes to send; empty for none.
     * @param int                   $status  HTTP status.
     * @param array<string, string> $headers Extra headers.
     */
    public function __construct(string $body, int $status, array $headers = [])
    {
        if ('' !== $body) {
            $headers = ['Content-Type' => 'text/plain; charset=utf-8'] + $headers;
        }
        parent::__construct($body, $status, $headers);
    }

    /**
     * The bytes to send.
     */
    public function body(): string
    {
        $data = $this->get_data();

        return is_string($data) ? $data : '';
    }
}
