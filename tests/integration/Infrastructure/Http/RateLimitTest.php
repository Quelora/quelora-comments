<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Http;

/**
 * Covers the rate limits of decision D70 with the original's windows, statuses and plain-text bodies
 * (specs/public-api.md §2.6): counted per address in a persistent object cache; without one, writes only, from the
 * rows the user already wrote.
 */
final class RateLimitTest extends HttpTestCase
{
    private const STRICT = 'Too many requests. Please slow down. [Strict]';

    private const GLOBAL = 'Too many requests. Please try again later. [Global]';

    public function test_with_a_persistent_cache_the_strict_limiter_answers_429_in_plain_text(): void
    {
        $this->usePersistentCache();
        for ($i = 1; $i <= 10; ++$i) {
            $this->assertSame(200, $this->dispatch('GET', '/posts/' . self::ENTITY . '/thread')->get_status());
        }

        $served = $this->serve('GET', '/posts/' . self::ENTITY . '/thread');

        $this->assertSame(429, $served['status']);
        $this->assertSame(self::STRICT, $served['body'], 'The exact bytes of the original.');
        $this->assertSame('text/plain; charset=utf-8', $served['headers']['Content-Type']);
        $this->assertSame('10', $served['headers']['RateLimit-Limit']);
        $this->assertSame('0', $served['headers']['RateLimit-Remaining']);
        $this->assertSame('2', $served['headers']['Retry-After']);
        $this->clock->advance(2000);
        $this->assertSame(200, $this->dispatch('GET', '/posts/' . self::ENTITY . '/thread')->get_status());
    }

    public function test_with_a_persistent_cache_the_global_limiter_allows_600_requests_a_minute(): void
    {
        $this->usePersistentCache();
        // /config has the global limiter only; under the strict one 600 a minute is unreachable.
        for ($i = 1; $i <= 600; ++$i) {
            $this->assertSame(200, $this->dispatch('GET', '/config')->get_status(), 'Request ' . $i);
        }

        $response = $this->dispatch('GET', '/config');

        $this->assertSame(429, $response->get_status());
        $this->assertSame(self::GLOBAL, $response->get_data());
        $this->assertSame('60', $response->get_headers()['Retry-After']);
    }

    public function test_the_tenant_header_is_checked_before_and_authentication_after_the_limiters(): void
    {
        $this->usePersistentCache();
        for ($i = 1; $i <= 10; ++$i) {
            $this->assertSame(401, $this->dispatch('PUT', '/posts/' . self::ENTITY . '/like')->get_status());
        }

        $this->assertSame(429, $this->dispatch('PUT', '/posts/' . self::ENTITY . '/like')->get_status());
        $this->assertSame(400, $this->dispatch('GET', '/health', ['X-Client-Id' => null])->get_status());
        $this->assertSame(
            400,
            $this->dispatch('PUT', '/posts/' . self::ENTITY . '/like', ['X-Client-Id' => null])->get_status()
        );
    }

    public function test_routes_without_limiters_are_never_limited(): void
    {
        $this->usePersistentCache();
        for ($i = 1; $i <= 30; ++$i) {
            $this->assertSame(200, $this->dispatch('GET', '/health')->get_status());
        }
    }

    public function test_without_a_persistent_cache_reads_are_not_limited(): void
    {
        $this->assertNoPersistentCache();
        for ($i = 1; $i <= 30; ++$i) {
            $this->assertSame(200, $this->dispatch('GET', '/posts/' . self::ENTITY . '/thread')->get_status());
        }
    }

    public function test_without_a_persistent_cache_writes_are_limited_from_the_rows_the_user_wrote(): void
    {
        $member = $this->member();
        $auth = ['Authorization' => 'Bearer ' . $member['token']];
        $this->likesBy($member['profileId'], 9, $this->clock->now - 1000);
        $this->assertSame(200, $this->dispatch('PUT', '/posts/' . self::ENTITY . '/like', $auth)->get_status());

        $this->likesBy($member['profileId'], 1, $this->clock->now - 1999);
        $served = $this->serve('PUT', '/posts/' . self::ENTITY . '/like', $auth);

        $this->assertSame(429, $served['status']);
        $this->assertSame(self::STRICT, $served['body']);
        $this->assertSame('text/plain; charset=utf-8', $served['headers']['Content-Type']);
        $this->assertSame(1, $this->state->likes[self::ENTITY], 'The refused write did not run.');
        $this->clock->advance(1000);
        $this->assertSame(200, $this->dispatch('PUT', '/posts/' . self::ENTITY . '/like', $auth)->get_status());
    }

    public function test_without_a_persistent_cache_the_global_limiter_counts_a_minute_of_rows(): void
    {
        $member = $this->member();
        $this->likesBy($member['profileId'], 600, $this->clock->now - 59000);

        $response = $this->dispatch(
            'PUT',
            '/posts/' . self::ENTITY . '/like',
            ['Authorization' => 'Bearer ' . $member['token']]
        );

        $this->assertSame(429, $response->get_status());
        $this->assertSame(self::GLOBAL, $response->get_data());
    }

    public function test_without_a_persistent_cache_anonymous_writes_get_401_not_429(): void
    {
        for ($i = 1; $i <= 15; ++$i) {
            $this->assertSame(401, $this->dispatch('PUT', '/posts/' . self::ENTITY . '/like')->get_status());
        }
    }
}
