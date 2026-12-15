<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Usage;

use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteResponse;

/**
 * The outbound HTTP of one service, each request reported as one call to that service (ExternalSpend), whether it
 * was answered or not: a request that times out costs the visitor's request its time all the same.
 */
final class MeteredRemoteHttp implements RemoteHttp
{
    /**
     * @param RemoteHttp $http    The HTTP client that sends.
     * @param string     $service The service the requests go to (ExternalSpend::SERVICES).
     */
    public function __construct(private RemoteHttp $http, private string $service)
    {
    }

    public function postJson(string $url, array $headers, array $body, float $timeout): RemoteResponse
    {
        ExternalSpend::record($this->service);

        return $this->http->postJson($url, $headers, $body, $timeout);
    }

    public function postForm(string $url, array $fields, float $timeout): RemoteResponse
    {
        ExternalSpend::record($this->service);

        return $this->http->postForm($url, $fields, $timeout);
    }

    public function get(string $url, array $headers, float $timeout): RemoteResponse
    {
        ExternalSpend::record($this->service);

        return $this->http->get($url, $headers, $timeout);
    }

    public function request(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        float $timeout,
        bool $publicOnly
    ): RemoteResponse {
        ExternalSpend::record($this->service);

        return $this->http->request($method, $url, $headers, $body, $timeout, $publicOnly);
    }
}
