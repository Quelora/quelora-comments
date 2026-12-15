<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Posts;

/**
 * Decision D70 on the posts routes: guest bodies are cached under the post's version, a write bumps it, and the
 * reader's own marks are laid over the cached body without ever entering it.
 */
final class ThreadCacheTest extends PostsTestCase
{
    public function test_with_a_persistent_cache_the_guest_page_is_served_until_a_write_bumps_the_post(): void
    {
        $this->usePersistentCache();
        $before = $this->threadIds();

        // Written around the API: nothing bumps the version, so the cached page is still served.
        $this->comment('LATE', $this->user2, 'Written around the API', -1000);
        $this->newRequest();
        $this->assertSame($before, $this->threadIds());

        $this->send('posts/like');
        $this->newRequest();
        $this->assertContains($this->vars['LATE'], $this->threadIds(), 'The like bumped the post version.');
    }

    public function test_without_a_persistent_cache_every_request_reads_the_database(): void
    {
        $this->assertNoPersistentCache();
        $this->threadIds();

        $this->comment('LATE', $this->user2, 'Written around the API', -1000);
        $this->newRequest();

        $this->assertContains($this->vars['LATE'], $this->threadIds());
    }

    public function test_a_readers_marks_never_reach_the_cached_body(): void
    {
        $this->usePersistentCache();
        $this->like($this->user1['profile'], 'comment', $this->vars['COMMENT_ID_2']);

        $user = $this->send('posts/thread-user')->body->comments->list;
        $this->newRequest();
        $guest = $this->dispatch('GET', '/posts/' . $this->post->entity . '/thread?sort=newest');

        $this->assertTrue($user[0]->authorLiked);
        $this->assertSame(
            [false, false],
            array_column($this->body($guest)['comments']['list'], 'authorLiked'),
            'The guest gets the cached body without user 1\'s marks.'
        );
        $this->assertSame('private, no-store', $this->serve('GET', '/posts/' . $this->post->entity . '/thread', [
            'Authorization' => 'Bearer ' . $this->user1['token'],
        ])['headers']['Cache-Control']);
    }

    /**
     * Ids of the guest's first page, newest first.
     *
     * @return list<string>
     */
    private function threadIds(): array
    {
        $response = $this->dispatch('GET', '/posts/' . $this->post->entity . '/thread?sort=newest');
        $this->assertSame(200, $response->get_status());

        return array_column($this->body($response)['comments']['list'], '_id');
    }
}
