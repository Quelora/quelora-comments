<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Profiles;

/**
 * The lists inside a profile are cached under the profile's version (decision D70): every write that changes what
 * they show bumps it, so the next read on a persistent object cache is current.
 */
final class ProfileCacheTest extends ProfilesTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        $this->usePersistentCache();
    }

    public function test_writes_refresh_the_cached_lists(): void
    {
        // Inside the edit window.
        $this->fresh('NESTED_REPLY_ID');
        $this->assertCount(1, $this->own()['bookmarks']);

        $this->call('POST', '/profile/' . $this->post->entity . '/bookmark');
        $this->assertSame([], $this->own()['bookmarks']);

        $this->assertSame(200, $this->call('PUT', '/posts/' . $this->post->entity . '/share')['status']);
        $this->assertCount(2, $this->own()['activity']['shares']);

        $this->call(
            'PATCH',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars['NESTED_REPLY_ID'] . '/edit',
            ['text' => 'Contract fixture nested reply, edited']
        );
        $this->assertSame('Contract fixture nested reply, edited', $this->own()['activity']['comments'][0]['text']);
    }

    public function test_blocks_refresh_both_profiles(): void
    {
        $this->assertSame([], $this->own()['blocked']);

        $this->call('POST', '/profile/' . $this->vars['AUTHOR_2'] . '/block');
        $this->assertSame(['fixturetwo'], array_column($this->own()['blocked'], 'name'));

        $this->call('DELETE', '/profile/' . $this->vars['AUTHOR_2'] . '/cancel-block');
        $this->assertSame([], $this->own()['blocked']);
    }

    /**
     * User 1's own profile, as a new request reads it.
     *
     * @return array<string, mixed>
     */
    private function own(): array
    {
        return $this->call('GET', '/profile/get')['body']['profile'];
    }
}
