<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Http\Access;

use Quelora\Comments\Infrastructure\Http\Access\CorsPolicy;
use Quelora\Comments\Tests\Integration\Infrastructure\Http\HttpTestCase;
use ReflectionFunction;
use WP_REST_Request;

/**
 * Core's CORS headers on the plugin's namespace (decision D140): kept for the site's own origins and the filter's,
 * not sent at all for any other origin, preflights included; other namespaces and requests without an `Origin`
 * unchanged. The test site's home and site URL is `http://example.org`.
 */
final class CorsHeadersTest extends HttpTestCase
{
    private CorsPolicy $policy;

    public function set_up(): void
    {
        parent::set_up();
        $this->policy = CorsPolicy::forSite();
        $this->policy->register();
    }

    public function tear_down(): void
    {
        $this->policy->unregister();
        unset($_SERVER['HTTP_ORIGIN']);
        parent::tear_down();
    }

    public function test_the_decision_for_each_origin(): void
    {
        $ours = new WP_REST_Request('GET', '/quelora/v1/posts/abc/thread');
        $core = new WP_REST_Request('GET', '/wp/v2/posts');
        $upper = new WP_REST_Request('GET', '/QUELORA/v1/posts/abc/thread');
        add_filter('quelora_comments_allowed_origins', static fn (array $origins): array => [
            ...$origins,
            'https://app.example.net',
        ]);

        $cases = [
            'own origin' => ['http://example.org', $ours, true],
            'own host over https' => ['https://example.org', $ours, true],
            'filtered origin' => ['https://app.example.net', $ours, true],
            'no origin' => [null, $ours, true],
            'foreign origin' => ['https://evil.example', $ours, false],
            'origin null' => ['null', $ours, false],
            'own host, another port' => ['http://example.org:8080', $ours, false],
            'foreign origin, core route' => ['https://evil.example', $core, true],
            'foreign origin, namespace in capitals (S-23)' => ['https://evil.example', $upper, false],
        ];
        foreach ($cases as $label => [$origin, $request, $kept]) {
            add_filter('rest_pre_serve_request', 'rest_send_cors_headers', 10, 4);
            if (null === $origin) {
                unset($_SERVER['HTTP_ORIGIN']);
            } else {
                $_SERVER['HTTP_ORIGIN'] = $origin;
            }

            $served = $this->policy->beforeServe(false, null, $request);

            $this->assertFalse($served, $label);
            $this->assertSame(
                $kept,
                false !== has_filter('rest_pre_serve_request', 'rest_send_cors_headers'),
                $label
            );
        }
    }

    public function test_a_foreign_origin_gets_no_cors_headers(): void
    {
        foreach (['GET', 'OPTIONS'] as $method) {
            $sent = $this->serve($method, '/health', ['Origin' => 'https://evil.example']);

            $headers = array_change_key_case($sent['headers']);
            $this->assertArrayNotHasKey('access-control-allow-origin', $headers, $method);
            $this->assertArrayNotHasKey('access-control-allow-credentials', $headers, $method);
            $this->assertArrayNotHasKey('access-control-allow-methods', $headers, $method);
        }
    }

    public function test_the_sites_own_origin_keeps_them(): void
    {
        // WordPress 7.2 sends them through the server, which the test captures; older versions call header().
        if ((new ReflectionFunction('rest_send_cors_headers'))->getNumberOfParameters() < 4) {
            $this->markTestSkipped('This WordPress sends its CORS headers with header(), which tests cannot read.');
        }

        $sent = $this->serve('GET', '/health', ['Origin' => 'http://example.org']);

        $headers = array_change_key_case($sent['headers']);
        $this->assertSame('http://example.org', $headers['access-control-allow-origin'] ?? null);
        $this->assertSame('true', $headers['access-control-allow-credentials'] ?? null);
    }
}
