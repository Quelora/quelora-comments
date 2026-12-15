<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository;

use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use RuntimeException;

/**
 * Covers `quelora_profile_likes`, the like toggle of posts and comments, and their counters (§6.1, §12.1).
 */
final class LikeRepositoryTest extends RepositoryTestCase
{
    private PostRecord $post;

    private ProfileRecord $alice;

    private ProfileRecord $bob;

    public function set_up(): void
    {
        parent::set_up();

        $this->post = $this->makePost();
        $this->alice = $this->makeProfile('alice');
        $this->bob = $this->makeProfile('bob');
    }

    public function test_liking_a_post_counts_on_the_post_and_the_liker(): void
    {
        $first = $this->likes()->toggle($this->alice->id, 'post', $this->post->id);
        $second = $this->likes()->toggle($this->bob->id, 'post', $this->post->id);

        $this->assertTrue($first->liked);
        $this->assertSame(1, $first->likesCount);
        $this->assertTrue($second->liked);
        $this->assertSame(2, $second->likesCount, 'The response carries the count after the update.');
        $this->assertSame(1, $this->counter('quelora_profiles', 'likesCount', $this->alice->id));
        $this->assertSame(1, $this->counter('quelora_profiles', 'likesCount', $this->bob->id));
    }

    public function test_unliking_a_post_decrements_both_counters(): void
    {
        $this->likes()->toggle($this->alice->id, 'post', $this->post->id);

        $toggle = $this->likes()->toggle($this->alice->id, 'post', $this->post->id);

        $this->assertFalse($toggle->liked);
        $this->assertSame(0, $toggle->likesCount);
        $this->assertSame(0, $this->counter('quelora_posts', 'likesCount', $this->post->id));
        $this->assertSame(0, $this->counter('quelora_profiles', 'likesCount', $this->alice->id));
        $this->assertNull($this->likes()->find($this->alice->id, 'post', $this->post->id));
    }

    public function test_liking_and_unliking_a_comment(): void
    {
        $comment = $this->makeComment($this->post, $this->bob);

        $liked = $this->likes()->toggle($this->alice->id, 'comment', $comment->id);
        $this->assertTrue($liked->liked);
        $this->assertSame(1, $liked->likesCount);
        $this->assertSame(1, $this->counter('quelora_comments', 'likesCount', $comment->id));
        $this->assertSame(1, $this->counter('quelora_profiles', 'likesCount', $this->alice->id));
        $this->assertSame(0, $this->counter('quelora_posts', 'likesCount', $this->post->id), 'Only the target.');

        $unliked = $this->likes()->toggle($this->alice->id, 'comment', $comment->id);
        $this->assertFalse($unliked->liked);
        $this->assertSame(0, $this->counter('quelora_comments', 'likesCount', $comment->id));
        $this->assertSame(0, $this->counter('quelora_profiles', 'likesCount', $this->alice->id));
    }

    public function test_a_like_on_a_post_and_on_a_comment_with_the_same_id_are_different_rows(): void
    {
        $like = new LikeRecord($this->ids->generate(), $this->alice->id, $this->post->id, 'comment', $this->now());
        $this->likes()->insert($like);

        $this->assertTrue($this->likes()->toggle($this->alice->id, 'post', $this->post->id)->liked);
    }

    public function test_a_second_like_of_the_same_target_is_a_duplicate_and_counts_nothing(): void
    {
        $this->likes()->toggle($this->alice->id, 'post', $this->post->id);
        $twin = new LikeRecord($this->ids->generate(), $this->alice->id, $this->post->id, 'post', $this->now());

        try {
            $this->likes()->insert($twin);
            $this->fail('Expected a duplicate.');
        } catch (DuplicateRow $duplicate) {
            $this->assertSame('profile_target', $duplicate->key());
        }

        $this->assertSame(1, $this->counter('quelora_posts', 'likesCount', $this->post->id));
        $this->assertSame(1, $this->counter('quelora_profiles', 'likesCount', $this->alice->id));
    }

    public function test_deleting_a_missing_like_changes_nothing(): void
    {
        $like = new LikeRecord($this->ids->generate(), $this->alice->id, $this->post->id, 'post', $this->now());

        $this->assertFalse($this->likes()->delete($like));
        $this->assertSame(0, $this->counter('quelora_posts', 'likesCount', $this->post->id));
        $this->assertSame(0, $this->counter('quelora_profiles', 'likesCount', $this->alice->id));
    }

    public function test_a_like_rolled_back_with_its_unit_of_work_leaves_no_counter(): void
    {
        try {
            $this->transaction->run(function (): void {
                $this->likes()->toggle($this->alice->id, 'post', $this->post->id);
                throw new RuntimeException('The activity insert failed.');
            });
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertNull($this->likes()->find($this->alice->id, 'post', $this->post->id));
        $this->assertSame(0, $this->counter('quelora_posts', 'likesCount', $this->post->id));
        $this->assertSame(0, $this->counter('quelora_profiles', 'likesCount', $this->alice->id));
    }

    public function test_liked_target_ids(): void
    {
        $one = $this->makeComment($this->post, $this->bob);
        $two = $this->makeComment($this->post, $this->bob);
        $three = $this->makeComment($this->post, $this->bob);
        $this->likes()->toggle($this->alice->id, 'comment', $one->id);
        $this->likes()->toggle($this->alice->id, 'comment', $three->id);
        $this->likes()->toggle($this->bob->id, 'comment', $two->id);

        $asked = [$one->id, $two->id, $three->id, $one->id];
        $liked = $this->likes()->likedTargetIds($this->alice->id, 'comment', $asked);
        sort($liked);

        $this->assertSame([$one->id, $three->id], $liked);
        $this->assertSame([], $this->likes()->likedTargetIds($this->alice->id, 'comment', []));
    }

    public function test_pages_by_profile_and_by_target(): void
    {
        $posts = [$this->post, $this->makePost(), $this->makePost()];
        $likes = [];
        foreach ($posts as $post) {
            $this->clock->advance(1000);
            $this->likes()->toggle($this->alice->id, 'post', $post->id);
            $likes[] = $this->likes()->find($this->alice->id, 'post', $post->id);
        }
        $this->clock->advance(1000);
        $this->likes()->toggle($this->bob->id, 'post', $this->post->id);

        $page = $this->likes()->pageByProfile($this->alice->id, null, 2);
        $this->assertSame([$posts[2]->id, $posts[1]->id], array_map(fn (LikeRecord $l): string => $l->fkId, $page));
        $next = $this->likes()->pageByProfile($this->alice->id, $page[1]->id, 2);
        $this->assertSame([$posts[0]->id], array_map(fn (LikeRecord $l): string => $l->fkId, $next));

        $likers = $this->likes()->pageByTarget('post', $this->post->id, null, 10);
        $this->assertSame(
            [$this->bob->id, $this->alice->id],
            array_map(fn (LikeRecord $l): string => $l->profileId, $likers)
        );
        $this->assertSame([], $this->likes()->pageByTarget('post', $this->post->id, $likes[0]?->id, 10));
        $this->assertEquals($likes[0], $this->likes()->findById((string) $likes[0]?->id));
    }

    public function test_counters_match_the_recount_formulas_after_toggles(): void
    {
        $comment = $this->makeComment($this->post, $this->bob);
        $this->likes()->toggle($this->alice->id, 'post', $this->post->id);
        $this->likes()->toggle($this->bob->id, 'post', $this->post->id);
        $this->likes()->toggle($this->alice->id, 'post', $this->post->id);
        $this->likes()->toggle($this->alice->id, 'comment', $comment->id);
        $this->likes()->toggle($this->bob->id, 'comment', $comment->id);
        $this->likes()->toggle($this->bob->id, 'comment', $comment->id);

        $this->assertCountersMatchRecount([$this->post->id], [$this->alice->id, $this->bob->id], [$comment->id]);
    }
}
