<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteResponse;

/**
 * Spaces requests out, four a second at most, for the opt-in tests against the development cloud: it limits its admin
 * routes to 10 requests in 2 seconds per IP address (`strictRateLimiter`), and a screen read makes several. Limits
 * per site key are cloud item C2.
 */
final class PacedRemoteHttp implements RemoteHttp
{
    /** When the last request left, shared by every paced transport of the run. */
    private static float $last = 0.0;

    public function __construct(private RemoteHttp $http)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function postJson(string $url, array $headers, array $body, float $timeout): RemoteResponse
    {
        $this->wait();

        return $this->http->postJson($url, $headers, $body, $timeout);
    }

    /**
     * {@inheritDoc}
     */
    public function postForm(string $url, array $fields, float $timeout): RemoteResponse
    {
        $this->wait();

        return $this->http->postForm($url, $fields, $timeout);
    }

    /**
     * {@inheritDoc}
     */
    public function get(string $url, array $headers, float $timeout): RemoteResponse
    {
        $this->wait();

        return $this->http->get($url, $headers, $timeout);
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
        $this->wait();

        return $this->http->request($method, $url, $headers, $body, $timeout, $publicOnly);
    }

    private function wait(): void
    {
        $wait = self::$last + 0.25 - microtime(true);
        if ($wait > 0) {
            usleep((int) ($wait * 1000000));
        }
        self::$last = microtime(true);
    }
}
