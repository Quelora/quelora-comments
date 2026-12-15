<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository;

use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;

/**
 * Covers `quelora_posts`: storage, lookups, unique indexes and the statics of the Post model.
 */
final class PostRepositoryTest extends RepositoryTestCase
{
    public function test_a_post_round_trips_with_its_types(): void
    {
        $post = new PostRecord(
            id: $this->ids->generate(),
            entity: '0123456789abcdef01234567',
            config: ['limits' => ['comment_text' => 300], 'tags' => []],
            createdAt: '2026-12-05 00:00:00.123',
            updatedAt: '2026-12-05 00:00:01.456',
            reference: 'https://example.org/a/',
            title: str_repeat('A title past the 100 characters Mongoose declares but never enforces. ', 2),
            type: 'article',
            description: "Ünïcode — and 'quotes'",
            sharesCount: -1,
            moreCommentsRef: [],
            metadata: [],
            wpPostId: 42
        );
        $this->posts()->insert($post);

        $found = $this->posts()->findById($post->id);

        $this->assertNotNull($found);
        $this->assertSame($post->config, $found->config);
        $this->assertSame([], $found->moreCommentsRef);
        $this->assertSame([], $found->metadata);
        $this->assertSame($post->title, $found->title);
        $this->assertSame($post->description, $found->description);
        $this->assertSame(-1, $found->sharesCount, 'Counters are signed.');
        $this->assertSame('2026-12-05 00:00:00.123', $found->createdAt, 'Milliseconds are kept.');
        $this->assertSame('active', $found->deletionStatus);
        $this->assertNull($found->deletionMovedToTrashAt);
        $this->assertSame(42, $found->wpPostId);
        $this->assertEquals($found, $this->posts()->findByEntity('0123456789abcdef01234567'));
        $this->assertEquals($found, $this->posts()->findByWpPostId(42));
        $this->assertNull($this->posts()->findById($this->ids->generate()));
    }

    public function test_empty_objects_are_stored_as_json_objects(): void
    {
        $post = $this->makePost();

        $config = $this->db()->get_var(
            $this->db()->prepare(
                'SELECT config FROM %i WHERE _id = %s',
                $this->tables->name('quelora_posts'),
                $post->id
            )
        );

        $this->assertSame('{}', $config);
    }

    public function test_entity_is_unique(): void
    {
        $post = $this->makePost();
        $twin = new PostRecord($this->ids->generate(), $post->entity, [], $this->now(), $this->now());

        $this->assertDuplicate('entity', fn () => $this->posts()->insert($twin));
    }

    public function test_wp_post_id_is_unique_but_null_is_not(): void
    {
        $this->makePost(7);
        $this->makePost();
        $this->makePost();

        $this->assertDuplicate('wp_post_id', fn () => $this->makePost(7));
    }

    public function test_the_primary_key_is_unique(): void
    {
        $post = $this->makePost();
        $twin = new PostRecord($post->id, '0123456789abcdef01234567', [], $this->now(), $this->now());

        $this->assertDuplicate('PRIMARY', fn () => $this->posts()->insert($twin));
    }

    public function test_add_share_increments_shares_count(): void
    {
        $post = $this->makePost();

        $this->assertSame(1, $this->posts()->addShare($post->id)?->sharesCount);
        $this->assertSame(2, $this->posts()->addShare($post->id)?->sharesCount);
        $this->assertNull($this->posts()->addShare($this->ids->generate()), 'An unknown post gives null.');
    }

    public function test_increment_and_decrement_comment(): void
    {
        $post = $this->makePost();

        $this->assertSame(1, $this->posts()->incrementComment($post->id)?->commentCount);
        $this->assertSame(2, $this->posts()->incrementComment($post->id)?->commentCount);
        $this->assertSame(1, $this->posts()->decrementComment($post->id)?->commentCount);
        $this->assertSame(0, $this->posts()->decrementComment($post->id)?->commentCount);
        $this->assertSame(-1, $this->posts()->decrementComment($post->id)?->commentCount, 'No clamping, as $inc.');
    }

    public function test_move_to_trash_and_restore(): void
    {
        $post = $this->makePost();
        $this->clock->advance(1234);

        $trashed = $this->posts()->moveToTrash($post->id, 3);

        $this->assertNotNull($trashed);
        $this->assertSame('trash', $trashed->deletionStatus);
        $this->assertSame('2026-12-05 00:00:01.234', $trashed->deletionMovedToTrashAt);
        $this->assertSame('2027-02-03 00:00:01.234', $trashed->deletionScheduledPurgeAt, 'Exactly 60 days later.');
        $this->assertSame(3, $trashed->deletionMovedByWpUserId);
        $this->assertNull($trashed->deletionMovedBy);
        $this->assertSame($post->updatedAt, $trashed->updatedAt, 'updated_at is not touched.');

        $restored = $this->posts()->restoreFromTrash($post->id);

        $this->assertNotNull($restored);
        $this->assertSame('active', $restored->deletionStatus);
        $this->assertNull($restored->deletionMovedToTrashAt);
        $this->assertNull($restored->deletionScheduledPurgeAt);
        $this->assertNull($restored->deletionMovedByWpUserId);
        $this->assertSame($post->updatedAt, $restored->updatedAt);
    }

    public function test_move_to_trash_without_a_user(): void
    {
        $post = $this->makePost();

        $this->assertNull($this->posts()->moveToTrash($post->id, null)?->deletionMovedByWpUserId);
        $this->assertSame(5_184_000_000, PostRepository::PURGE_DELAY_MS);
    }

    /**
     * @param callable(): mixed $write
     */
    private function assertDuplicate(string $key, callable $write): void
    {
        try {
            $write();
            $this->fail("Expected a duplicate on {$key}.");
        } catch (DuplicateRow $duplicate) {
            $this->assertSame($key, $duplicate->key());
        }
    }
}
