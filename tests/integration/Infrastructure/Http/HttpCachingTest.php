<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Http;

/**
 * Covers the HTTP caching headers of decision D70: public reads answered to guests are cacheable for 60 s with an
 * ETag and 304 revalidation; answers to authenticated requests are never stored.
 */
final class HttpCachingTest extends HttpTestCase
{
    public function test_a_guest_read_is_publicly_cacheable_for_60_seconds(): void
    {
        $headers = $this->dispatch('GET', '/posts/' . self::ENTITY . '/thread')->get_headers();

        $this->assertSame('public, max-age=60', $headers['Cache-Control']);
        $this->assertSame('Authorization', $headers['Vary']);
        $this->assertMatchesRegularExpression('/^W\/"[0-9a-f]{32}"$/', $headers['ETag']);
    }

    public function test_a_matching_etag_answers_304_without_a_body_until_the_page_changes(): void
    {
        $member = $this->member();
        $thread = '/posts/' . self::ENTITY . '/thread';
        $etag = $this->dispatch('GET', $thread)->get_headers()['ETag'];

        $served = $this->serve('GET', $thread, ['If-None-Match' => $etag]);

        $this->assertSame(304, $served['status']);
        $this->assertSame('', $served['body']);
        $this->assertSame($etag, $served['headers']['ETag']);
        $this->assertSame('public, max-age=60', $served['headers']['Cache-Control']);
        $this->assertSame(304, $this->serve('GET', $thread, ['If-None-Match' => '"x", ' . $etag])['status']);

        $this->dispatch('PUT', '/posts/' . self::ENTITY . '/like', ['Authorization' => 'Bearer ' . $member['token']]);
        $served = $this->serve('GET', $thread, ['If-None-Match' => $etag]);

        $this->assertSame(200, $served['status']);
        $this->assertNotSame($etag, $served['headers']['ETag']);
        $this->assertStringContainsString('"likes":1', $served['body']);
    }

    public function test_authenticated_answers_are_private_and_not_stored(): void
    {
        $auth = ['Authorization' => 'Bearer ' . $this->member()['token']];

        $read = $this->dispatch('GET', '/posts/' . self::ENTITY . '/thread', $auth)->get_headers();
        $write = $this->dispatch('PUT', '/posts/' . self::ENTITY . '/like', $auth)->get_headers();

        $this->assertSame('private, no-store', $read['Cache-Control']);
        $this->assertArrayNotHasKey('ETag', $read);
        $this->assertSame('private, no-store', $write['Cache-Control']);
    }

    public function test_errors_and_routes_without_guest_caching_get_no_caching_headers(): void
    {
        $error = $this->dispatch('GET', '/posts/not-an-entity/thread')->get_headers();
        $other = $this->dispatch('GET', '/health')->get_headers();

        $this->assertArrayNotHasKey('Cache-Control', $error);
        $this->assertArrayNotHasKey('Cache-Control', $other);
        $this->assertArrayNotHasKey('ETag', $other);
    }
}
