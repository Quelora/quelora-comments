<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository;

use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Bookmarks\BookmarkRecord;

/**
 * Covers `quelora_profile_bookmarks`, the bookmark toggle and `profiles.bookmarksCount` (§6.2, §12.1).
 */
final class BookmarkRepositoryTest extends RepositoryTestCase
{
    public function test_toggle_adds_and_removes_a_bookmark_with_its_counter(): void
    {
        $post = $this->makePost();
        $alice = $this->makeProfile('alice');

        $this->assertTrue($this->bookmarks()->toggle($alice->id, $post->id));
        $this->assertSame(1, $this->counter('quelora_profiles', 'bookmarksCount', $alice->id));
        $this->assertNotNull($this->bookmarks()->find($alice->id, $post->id));

        $this->assertFalse($this->bookmarks()->toggle($alice->id, $post->id));
        $this->assertSame(0, $this->counter('quelora_profiles', 'bookmarksCount', $alice->id));
        $this->assertNull($this->bookmarks()->find($alice->id, $post->id));
    }

    public function test_a_post_is_bookmarked_once_per_profile(): void
    {
        $post = $this->makePost();
        $alice = $this->makeProfile('alice');
        $this->bookmarks()->toggle($alice->id, $post->id);

        try {
            $this->bookmarks()->insert(new BookmarkRecord($this->ids->generate(), $alice->id, $post->id, $this->now()));
            $this->fail('Expected a duplicate.');
        } catch (DuplicateRow $duplicate) {
            $this->assertSame('profile_post', $duplicate->key());
        }

        $this->assertSame(1, $this->counter('quelora_profiles', 'bookmarksCount', $alice->id));
    }

    public function test_deleting_a_missing_bookmark_changes_nothing(): void
    {
        $alice = $this->makeProfile('alice');
        $missing = new BookmarkRecord($this->ids->generate(), $alice->id, $this->ids->generate(), $this->now());

        $this->assertFalse($this->bookmarks()->delete($missing));
        $this->assertSame(0, $this->counter('quelora_profiles', 'bookmarksCount', $alice->id));
    }

    public function test_pages_by_profile_and_recount(): void
    {
        $alice = $this->makeProfile('alice');
        $posts = [$this->makePost(), $this->makePost(), $this->makePost()];
        foreach ($posts as $post) {
            $this->clock->advance(1000);
            $this->bookmarks()->toggle($alice->id, $post->id);
        }
        $this->bookmarks()->toggle($alice->id, $posts[1]->id);

        $page = $this->bookmarks()->pageByProfile($alice->id, null, 10);

        $this->assertSame(
            [$posts[2]->id, $posts[0]->id],
            array_map(fn (BookmarkRecord $b): string => $b->postId, $page)
        );
        $this->assertSame([$posts[0]->id], array_map(
            fn (BookmarkRecord $b): string => $b->postId,
            $this->bookmarks()->pageByProfile($alice->id, $page[0]->id, 10)
        ));
        $this->assertCountersMatchRecount([], [$alice->id], []);
    }
}
