<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository;

use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\DeletedByAuthor;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\RowNotFound;
use RuntimeException;

/**
 * Covers `quelora_comments` and every counter a comment write changes (specs/data-model.md §5.3, §5.4, §12),
 * including the decrements the original misses (decision D6).
 */
final class CommentRepositoryTest extends RepositoryTestCase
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

    public function test_a_comment_round_trips_with_its_types(): void
    {
        $comment = new CommentRecord(
            id: $this->ids->generate(),
            post: $this->post->id,
            entity: $this->post->entity,
            profileId: $this->alice->id,
            author: $this->alice->author,
            text: "Ünïcode 👍🏽 and 'quotes'",
            createdAt: '2026-12-05 00:00:00.987',
            updatedAt: '2026-12-05 00:00:00.987',
            root: null,
            language: 'en',
            trustSnapshotLevel: 0,
            trustSnapshotInitialScore: 2.5,
            rankingScore: 1.2345678901234e-7
        );
        $this->comments()->insert($comment);

        $this->assertEquals($comment, $this->comments()->findById($comment->id));
        $this->assertNull($this->comments()->findById($this->ids->generate()));
    }

    public function test_creating_a_comment_counts_it_on_the_post_and_the_profile(): void
    {
        $this->makeComment($this->post, $this->alice);

        $this->assertSame(1, $this->counter('quelora_posts', 'commentCount', $this->post->id));
        $this->assertSame(1, $this->counter('quelora_profiles', 'commentsCount', $this->alice->id));
        $this->assertSame(0, $this->counter('quelora_profiles', 'commentsCount', $this->bob->id));
    }

    public function test_creating_a_reply_also_counts_it_on_the_parent(): void
    {
        $comment = $this->makeComment($this->post, $this->alice);
        $reply = $this->makeComment($this->post, $this->bob, $comment);
        $this->makeComment($this->post, $this->alice, $reply);

        $this->assertSame(3, $this->counter('quelora_posts', 'commentCount', $this->post->id));
        $this->assertSame(1, $this->counter('quelora_comments', 'repliesCount', $comment->id), 'Direct replies only.');
        $this->assertSame(1, $this->counter('quelora_comments', 'repliesCount', $reply->id));
        $this->assertSame(2, $this->counter('quelora_profiles', 'commentsCount', $this->alice->id));
        $this->assertSame(1, $this->counter('quelora_profiles', 'commentsCount', $this->bob->id));
    }

    public function test_an_invisible_row_is_not_counted(): void
    {
        $comment = $this->newComment($this->post, $this->alice);
        $hidden = new CommentRecord(
            $comment->id,
            $comment->post,
            $comment->entity,
            $comment->profileId,
            $comment->author,
            $comment->text,
            $comment->createdAt,
            $comment->updatedAt,
            visible: false
        );
        $this->comments()->insert($hidden);

        $this->assertSame(0, $this->counter('quelora_posts', 'commentCount', $this->post->id));
        $this->assertSame(0, $this->counter('quelora_profiles', 'commentsCount', $this->alice->id));
    }

    public function test_the_primary_key_is_unique_and_a_failed_insert_counts_nothing(): void
    {
        $comment = $this->makeComment($this->post, $this->alice);

        try {
            $this->comments()->insert($comment);
            $this->fail('Expected a duplicate.');
        } catch (DuplicateRow $duplicate) {
            $this->assertSame('PRIMARY', $duplicate->key());
        }

        $this->assertSame(1, $this->counter('quelora_posts', 'commentCount', $this->post->id));
        $this->assertSame(1, $this->counter('quelora_profiles', 'commentsCount', $this->alice->id));
    }

    public function test_owner_delete_of_a_comment_decrements_the_post_and_the_profile(): void
    {
        $comment = $this->makeComment($this->post, $this->alice);
        $this->clock->advance(10);

        $deleted = $this->comments()->deleteByOwner($comment->id);

        $this->assertFalse($deleted->visible);
        $this->assertSame($this->now(), $deleted->updatedAt);
        $this->assertSame(0, $this->counter('quelora_posts', 'commentCount', $this->post->id));
        // D6: the original never decrements commentsCount on owner delete (§17-D4).
        $this->assertSame(0, $this->counter('quelora_profiles', 'commentsCount', $this->alice->id));
    }

    public function test_owner_delete_of_a_reply_decrements_the_parent_the_post_and_the_profile(): void
    {
        $comment = $this->makeComment($this->post, $this->alice);
        $reply = $this->makeComment($this->post, $this->bob, $comment);

        $this->comments()->deleteByOwner($reply->id);

        // D6: the original changes no counter when a reply is deleted (§17-D5).
        $this->assertSame(0, $this->counter('quelora_comments', 'repliesCount', $comment->id));
        $this->assertSame(1, $this->counter('quelora_posts', 'commentCount', $this->post->id));
        $this->assertSame(0, $this->counter('quelora_profiles', 'commentsCount', $this->bob->id));
        $this->assertSame(1, $this->counter('quelora_profiles', 'commentsCount', $this->alice->id));
    }

    public function test_deleting_twice_counts_once(): void
    {
        $comment = $this->makeComment($this->post, $this->alice);

        $this->comments()->deleteByOwner($comment->id);
        $again = $this->comments()->deleteByOwner($comment->id);

        $this->assertFalse($again->visible);
        $this->assertSame(0, $this->counter('quelora_posts', 'commentCount', $this->post->id));
        $this->assertSame(0, $this->counter('quelora_profiles', 'commentsCount', $this->alice->id));
    }

    public function test_hide_decrements_the_parent_and_the_visible_counts(): void
    {
        $comment = $this->makeComment($this->post, $this->alice);
        $reply = $this->makeComment($this->post, $this->bob, $comment);

        $hidden = $this->comments()->hide($reply->id);

        $this->assertFalse($hidden->visible);
        $this->assertSame(0, $this->counter('quelora_comments', 'repliesCount', $comment->id));
        // D6: posts.commentCount counts visible comments and replies; the original hide never touches it (§17-D5).
        $this->assertSame(1, $this->counter('quelora_posts', 'commentCount', $this->post->id));
        $this->assertSame(0, $this->counter('quelora_profiles', 'commentsCount', $this->bob->id));
    }

    public function test_hide_is_idempotent(): void
    {
        $comment = $this->makeComment($this->post, $this->alice);
        $reply = $this->makeComment($this->post, $this->bob, $comment);

        $this->comments()->hide($reply->id);
        $this->comments()->hide($reply->id);

        $this->assertSame(0, $this->counter('quelora_comments', 'repliesCount', $comment->id));
        $this->assertSame(1, $this->counter('quelora_posts', 'commentCount', $this->post->id));
    }

    public function test_unhide_restores_every_count(): void
    {
        $comment = $this->makeComment($this->post, $this->alice);
        $reply = $this->makeComment($this->post, $this->bob, $comment);
        $this->comments()->hide($reply->id);

        $shown = $this->comments()->unhide($reply->id);
        $this->comments()->unhide($reply->id);

        $this->assertTrue($shown->visible);
        $this->assertSame(1, $this->counter('quelora_comments', 'repliesCount', $comment->id));
        $this->assertSame(2, $this->counter('quelora_posts', 'commentCount', $this->post->id));
        $this->assertSame(1, $this->counter('quelora_profiles', 'commentsCount', $this->bob->id));
    }

    public function test_hide_and_unhide_keep_updated_at(): void
    {
        $comment = $this->makeComment($this->post, $this->alice);

        $this->clock->advance(60000);
        $hidden = $this->comments()->hide($comment->id);
        $this->clock->advance(60000);
        $shown = $this->comments()->unhide($comment->id);

        // D52: a moderator's hide is not an edit; only the owner's delete moves updated_at.
        $this->assertSame($comment->updatedAt, $hidden->updatedAt);
        $this->assertSame($comment->updatedAt, $shown->updatedAt);
    }

    public function test_unhide_of_a_reply_whose_parent_is_gone(): void
    {
        $orphan = new CommentRecord(
            id: $this->ids->generate(),
            post: $this->post->id,
            entity: $this->post->entity,
            profileId: $this->bob->id,
            author: $this->bob->author,
            text: 'Orphan',
            createdAt: $this->now(),
            updatedAt: $this->now(),
            parent: $this->ids->generate(),
            visible: false,
            hiddenBy: CommentRecord::HIDDEN_BY_MODERATOR
        );
        $this->comments()->insert($orphan);

        $this->assertTrue($this->comments()->unhide($orphan->id)->visible);
        $this->assertSame(1, $this->counter('quelora_posts', 'commentCount', $this->post->id));
    }

    public function test_each_removal_records_who_made_the_comment_invisible(): void
    {
        $byAuthor = $this->makeComment($this->post, $this->alice);
        $byModerator = $this->makeComment($this->post, $this->bob);

        $this->assertNull($byAuthor->hiddenBy);
        $this->assertSame('author', $this->comments()->deleteByOwner($byAuthor->id)->hiddenBy);
        $this->assertSame('moderator', $this->comments()->hide($byModerator->id)->hiddenBy);
        // Hiding a deleted comment, or deleting a hidden one, keeps the first origin.
        $this->assertSame('author', $this->comments()->hide($byAuthor->id)->hiddenBy);
        $this->assertSame('moderator', $this->comments()->deleteByOwner($byModerator->id)->hiddenBy);

        $shown = $this->comments()->unhide($byModerator->id);
        $this->assertTrue($shown->visible);
        $this->assertNull($shown->hiddenBy, 'Cleared when shown.');
    }

    public function test_unhide_refuses_a_comment_its_author_deleted_and_changes_nothing(): void
    {
        $comment = $this->makeComment($this->post, $this->alice);
        $reply = $this->makeComment($this->post, $this->bob, $comment);
        $deleted = $this->comments()->deleteByOwner($reply->id);

        try {
            $this->comments()->unhide($reply->id);
            $this->fail('Expected a refusal.');
        } catch (DeletedByAuthor $refusal) {
            $this->assertSame('The comment was deleted by its author.', $refusal->getMessage());
        }

        $this->assertEquals($deleted, $this->comments()->findById($reply->id));
        $this->assertSame(0, $this->counter('quelora_comments', 'repliesCount', $comment->id));
        $this->assertSame(1, $this->counter('quelora_posts', 'commentCount', $this->post->id));
        $this->assertSame(0, $this->counter('quelora_profiles', 'commentsCount', $this->bob->id));
    }

    public function test_an_invisible_comment_stored_without_an_origin_counts_as_deleted_by_its_author(): void
    {
        $comment = new CommentRecord(
            id: $this->ids->generate(),
            post: $this->post->id,
            entity: $this->post->entity,
            profileId: $this->bob->id,
            author: $this->bob->author,
            text: 'Imported, already deleted',
            createdAt: $this->now(),
            updatedAt: $this->now(),
            visible: false
        );
        $this->comments()->insert($comment);

        $stored = $this->comments()->findById($comment->id);
        $this->assertSame('author', $stored?->hiddenBy);
        $this->assertTrue($stored->deletedByAuthor());
        $this->expectException(DeletedByAuthor::class);
        $this->comments()->unhide($comment->id);
    }

    public function test_hide_and_unhide_of_an_unknown_comment(): void
    {
        foreach (['hide', 'unhide', 'deleteByOwner'] as $method) {
            try {
                $this->comments()->{$method}($this->ids->generate());
                $this->fail("{$method} of an unknown comment throws.");
            } catch (RowNotFound $notFound) {
                $this->assertSame('Comment not found', $notFound->getMessage());
            }
        }
    }

    public function test_like_and_reply_statics(): void
    {
        $comment = $this->makeComment($this->post, $this->alice);

        $this->assertTrue($this->comments()->incrementLikes($comment->id));
        $this->assertTrue($this->comments()->incrementLikes($comment->id));
        $this->assertTrue($this->comments()->decrementLikes($comment->id));
        $this->assertTrue($this->comments()->incrementReplies($comment->id));
        $this->assertTrue($this->comments()->decrementReplies($comment->id));
        $this->assertTrue($this->comments()->decrementReplies($comment->id));
        $this->assertFalse($this->comments()->incrementLikes($this->ids->generate()));

        $this->assertSame(1, $this->counter('quelora_comments', 'likesCount', $comment->id));
        $this->assertSame(-1, $this->counter('quelora_comments', 'repliesCount', $comment->id), 'Signed, as $inc.');
    }

    public function test_edit_changes_text_language_scores_and_updated_at_only(): void
    {
        $comment = $this->makeComment($this->post, $this->alice);
        $this->clock->advance(42);
        $scores = [
            'toxicity' => 0.125,
            'severe_toxicity' => 0.0,
            'obscene' => 0.5,
            'threat' => 0.0,
            'insult' => 0.25,
            'identity_attack' => 0.0,
        ];

        $edited = $this->comments()->edit($comment->id, 'New text', 'en', 0.125, $scores);

        $this->assertNotNull($edited);
        $this->assertSame('New text', $edited->text);
        $this->assertSame('en', $edited->language);
        $this->assertSame(0.125, $edited->toxicityScore);
        $this->assertSame($scores, $edited->toxicityScores);
        $this->assertSame($this->now(), $edited->updatedAt);
        $this->assertSame($comment->createdAt, $edited->createdAt);
        $this->assertSame($comment->rankingScore, $edited->rankingScore);

        // A new text that was not scored has no scores (decision D25).
        $unscored = $this->comments()->edit($comment->id, 'Newer text', 'en', null, null);

        $this->assertNotNull($unscored);
        $this->assertNull($unscored->toxicityScore);
        $this->assertNull($unscored->toxicityScores);
        $this->assertNull($this->comments()->edit($this->ids->generate(), 'Text', 'en', null, null));
    }

    public function test_a_failed_unit_of_work_rolls_the_comment_and_its_counters_back(): void
    {
        try {
            $this->transaction->run(function (): void {
                $this->comments()->insert($this->newComment($this->post, $this->alice));
                throw new RuntimeException('The activity insert failed.');
            });
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertSame(0, $this->countRows('quelora_comments', 'post', $this->post->id));
        $this->assertSame(0, $this->counter('quelora_posts', 'commentCount', $this->post->id));
        $this->assertSame(0, $this->counter('quelora_profiles', 'commentsCount', $this->alice->id));
    }

    public function test_top_level_pages_follow_the_id_cursor(): void
    {
        $first = $this->makeComment($this->post, $this->alice);
        $second = $this->makeComment($this->post, $this->bob);
        $this->makeComment($this->post, $this->alice, $first);
        $third = $this->makeComment($this->post, $this->alice);
        $this->comments()->hide($second->id);
        $other = $this->makePost();
        $this->makeComment($other, $this->alice);

        $newest = $this->comments()->pageTopLevel($this->post->id, null, true, 1);
        $this->assertSame([$third->id], self::ids($newest));
        $page = $this->comments()->pageTopLevel($this->post->id, $third->id, true, 5);
        $this->assertSame([$first->id], self::ids($page));
        $this->assertSame(
            [$third->id, $second->id, $first->id],
            self::ids($this->comments()->pageTopLevel($this->post->id, null, true, 5, false)),
            'Hidden comments are included on request.'
        );
        $this->assertSame(
            [$first->id, $third->id],
            self::ids($this->comments()->pageTopLevel($this->post->id, null, false, 5))
        );
        $page = $this->comments()->pageTopLevel($this->post->id, $first->id, false, 5);
        $this->assertSame([$third->id], self::ids($page));
    }

    public function test_reply_pages_follow_the_id_cursor(): void
    {
        $comment = $this->makeComment($this->post, $this->alice);
        $one = $this->makeComment($this->post, $this->bob, $comment);
        $two = $this->makeComment($this->post, $this->alice, $comment);
        $this->makeComment($this->post, $this->alice, $one);

        $page = $this->comments()->pageReplies($comment->id, null, false, 10);
        $this->assertSame([$one->id, $two->id], self::ids($page));
        $this->assertSame([$two->id], self::ids($this->comments()->pageReplies($comment->id, $one->id, false, 10)));
        $this->assertSame([$one->id], self::ids($this->comments()->pageReplies($comment->id, $two->id, true, 10)));
    }

    public function test_profile_pages_follow_the_created_at_of_the_last_id(): void
    {
        $first = $this->makeComment($this->post, $this->alice);
        $second = $this->makeComment($this->post, $this->alice);
        $deleted = $this->makeComment($this->post, $this->alice);
        $third = $this->makeComment($this->post, $this->alice);
        $this->makeComment($this->post, $this->bob);
        $this->comments()->deleteByOwner($deleted->id);

        $page = $this->comments()->pageByProfile($this->alice->id, null, 2);
        $this->assertSame([$third->id, $second->id], self::ids($page));
        $this->assertSame([$first->id], self::ids($this->comments()->pageByProfile($this->alice->id, $second->id, 2)));
    }

    public function test_counters_match_the_recount_formulas_after_mixed_writes(): void
    {
        $a = $this->makeComment($this->post, $this->alice);
        $b = $this->makeComment($this->post, $this->bob, $a);
        $c = $this->makeComment($this->post, $this->alice, $b);
        $d = $this->makeComment($this->post, $this->bob, $a);
        $e = $this->makeComment($this->post, $this->bob);
        $this->comments()->hide($b->id);
        $this->comments()->deleteByOwner($d->id);
        $this->comments()->deleteByOwner($e->id);
        $this->comments()->unhide($b->id);
        $this->comments()->hide($c->id);
        $this->comments()->hide($a->id);

        $this->assertCountersMatchRecount(
            [$this->post->id],
            [$this->alice->id, $this->bob->id],
            [$a->id, $b->id, $c->id, $d->id, $e->id]
        );
    }

    /**
     * @param list<CommentRecord> $comments
     * @return list<string>
     */
    private static function ids(array $comments): array
    {
        return array_map(static fn (CommentRecord $comment): string => $comment->id, $comments);
    }
}
