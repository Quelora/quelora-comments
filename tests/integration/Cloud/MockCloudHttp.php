<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud;

use Quelora\Comments\Infrastructure\Http\Remote\RemoteFailure;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;
use WP_Error;

/**
 * Serves the mock cloud's two hosts through `pre_http_request`, so the plugin's real HTTP path (WordPressRemoteHttp,
 * WordPress's HTTP API) is exercised and nothing reaches the network. Requests to other hosts are left to the test
 * bootstrap, which fails them.
 */
final class MockCloudHttp
{
    public function __construct(public MockCloud $cloud)
    {
    }

    /**
     * Hooks the mock in.
     */
    public function register(): void
    {
        add_filter('pre_http_request', [$this, 'answer'], 10, 3);
    }

    /**
     * Unhooks it.
     */
    public function unregister(): void
    {
        remove_filter('pre_http_request', [$this, 'answer'], 10);
    }

    /**
     * The `pre_http_request` filter.
     *
     * @param mixed                $preempt What an earlier callback returned.
     * @param array<string, mixed> $args    The request.
     * @param string               $url     The URL.
     * @return mixed
     */
    public function answer($preempt, $args, $url)
    {
        if (false !== $preempt) {
            return $preempt;
        }
        $origin = 'https://' . (string) wp_parse_url((string) $url, PHP_URL_HOST);
        if (!in_array($origin, [MockCloud::DASHBOARD, MockCloud::PUBLIC_API], true)) {
            return $preempt;
        }
        $headers = is_array($args['headers'] ?? null) ? $args['headers'] : [];
        try {
            $response = $this->cloud->request(
                strtoupper((string) ($args['method'] ?? 'GET')),
                (string) $url,
                array_map('strval', $headers),
                is_string($args['body'] ?? null) ? $args['body'] : null,
                (float) ($args['timeout'] ?? 5),
                (bool) ($args['reject_unsafe_urls'] ?? false)
            );
        } catch (RemoteFailure $failure) {
            return new WP_Error('http_request_failed', $failure->getMessage());
        }

        return [
            'headers' => $response->headers,
            'body' => $response->body,
            'response' => ['code' => $response->status, 'message' => ''],
            'cookies' => [],
            'filename' => null,
        ];
    }
}
