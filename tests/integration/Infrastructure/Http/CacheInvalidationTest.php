<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Http;

/**
 * Covers the version keys of decision D70 through the API: a write to a post invalidates its cached thread pages
 * at once, in the same request and, with a persistent object cache, for later requests.
 */
final class CacheInvalidationTest extends HttpTestCase
{
    public function test_with_a_persistent_cache_a_write_invalidates_the_cached_thread_in_the_same_request(): void
    {
        $this->usePersistentCache();
        $this->assertAWriteInvalidatesTheCachedThread();
    }

    public function test_with_a_drop_in_a_write_invalidates_the_cached_thread_in_the_same_request(): void
    {
        $this->useDropInCache();
        $this->assertAWriteInvalidatesTheCachedThread();
    }

    /**
     * A like bumps the post's version: the same request and later ones get a fresh page, cached in turn.
     */
    private function assertAWriteInvalidatesTheCachedThread(): void
    {
        $member = $this->member();
        $thread = '/posts/' . self::ENTITY . '/thread';

        $this->assertSame(0, $this->body($this->dispatch('GET', $thread))['likes']);
        $this->newRequest();
        $this->assertSame(0, $this->body($this->dispatch('GET', $thread))['likes']);
        $this->assertSame(1, $this->state->computed, 'The next request read the cached page.');

        $this->dispatch('PUT', '/posts/' . self::ENTITY . '/like', ['Authorization' => 'Bearer ' . $member['token']]);

        $likes = $this->body($this->dispatch('GET', $thread))['likes'];
        $this->assertSame(1, $likes, 'Same request: fresh page.');
        $this->assertSame(2, $this->state->computed);
        $this->newRequest();
        $this->assertSame(1, $this->body($this->dispatch('GET', $thread))['likes'], 'Later requests too.');
        $this->assertSame(2, $this->state->computed, 'The new version is cached in turn.');
    }

    public function test_without_a_persistent_cache_pages_live_for_one_request_and_writes_still_invalidate_them(): void
    {
        $this->assertNoPersistentCache();
        $member = $this->member();
        $thread = '/posts/' . self::ENTITY . '/thread';

        $this->dispatch('GET', $thread);
        $this->dispatch('GET', $thread);
        $this->assertSame(1, $this->state->computed, 'Memoised within the request.');

        $this->dispatch('PUT', '/posts/' . self::ENTITY . '/like', ['Authorization' => 'Bearer ' . $member['token']]);

        $this->assertSame(1, $this->body($this->dispatch('GET', $thread))['likes']);
        $this->assertSame(2, $this->state->computed, 'The write invalidated the memoised page.');
        $this->newRequest();
        $this->dispatch('GET', $thread);
        $this->assertSame(3, $this->state->computed, 'Nothing is shared between requests.');
    }

    public function test_per_user_marks_are_added_to_the_shared_guest_page(): void
    {
        $this->usePersistentCache();
        $member = $this->member();
        $thread = '/posts/' . self::ENTITY . '/thread';

        $guest = $this->body($this->dispatch('GET', $thread));
        $user = $this->body($this->dispatch('GET', $thread, ['Authorization' => 'Bearer ' . $member['token']]));

        $this->assertArrayNotHasKey('viewer', $guest);
        $this->assertArrayHasKey('viewer', $user);
        $this->assertSame(1, $this->state->computed);
    }
}
