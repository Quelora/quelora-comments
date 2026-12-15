<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

/**
 * `PATCH .../edit` and `DELETE .../delete` (specs/public-api.md §5.3, §5.4) against the golden fixtures, with the
 * counters checked after every delete (decision D6). OwnCommentsContractPersistentCacheTest runs the same cases on
 * a persistent object cache.
 */
class OwnCommentsContractTest extends CommentsTestCase
{
    public function test_an_edit_answers_as_recorded(): void
    {
        $this->fresh('COMMENT_ID');

        $this->assertRecorded('comments/edit');

        $row = $this->rowById($this->vars['COMMENT_ID']);
        $this->assertSame('Contract fixture comment (edited)', $row['text']);
        $this->assertGreaterThan($row['created_at'], $row['updated_at']);
    }

    public function test_edit_errors_answer_as_recorded(): void
    {
        foreach (['edit-not-owner', 'edit-invalid-id', 'edit-empty-text'] as $case) {
            $this->assertRecorded('comments/' . $case);
        }

        $this->assertSame('Contract fixture comment (edited)', $this->rowById($this->vars['COMMENT_ID'])['text']);
    }

    public function test_the_edit_window_closes_after_five_minutes(): void
    {
        // COMMENT_ID is 50 minutes old: the pipeline passes, the window refuses.
        $response = $this->send('comments/edit');

        $this->assertSame(403, $response->status);
        $this->assertEquals((object) ['message' => 'The time to edit this comment has expired.'], $response->body);
    }

    public function test_the_post_sets_the_edit_window_and_may_refuse_edits(): void
    {
        $this->configurePost('{"editing":{"edit_time_limit":60}}');
        $this->assertSame(200, $this->send('comments/edit')->status);

        $this->configurePost('{"editing":{"allow_edits":false}}');
        $response = $this->send('comments/edit');
        $this->assertSame(403, $response->status);
        $this->assertEquals((object) ['message' => 'Editing comments is not allowed for this post.'], $response->body);
    }

    public function test_a_delete_answers_as_recorded_and_uncounts_the_comment(): void
    {
        $this->undeleted();
        $posts = $this->postComments();
        $user1 = $this->profileCounter($this->user1['profile']->id, 'commentsCount');

        $this->assertRecorded('comments/delete-not-owner');
        $this->assertRecorded('comments/delete-invalid-id');
        $this->assertRecorded('comments/delete');
        $this->assertRecorded('comments/delete-already-deleted');

        $this->assertSame($posts - 1, $this->postComments());
        $this->assertSame($this->visibleComments(), $this->postComments());
        $this->assertSame($user1 - 1, $this->profileCounter($this->user1['profile']->id, 'commentsCount'));
    }

    public function test_deleting_a_reply_uncounts_it_from_its_parent(): void
    {
        // Decision D6: the original kept counting a deleted reply in the post and its parent.
        $posts = $this->postComments();
        $replies = $this->commentCounter($this->vars['REPLY_ID_2'], 'repliesCount');
        $this->vars['DELETE_ID'] = $this->vars['NESTED_REPLY_ID'];

        $this->assertSame(200, $this->send('comments/delete')->status);

        $this->assertSame($posts - 1, $this->postComments());
        $this->assertSame($replies - 1, $this->commentCounter($this->vars['REPLY_ID_2'], 'repliesCount'));
    }

    public function test_the_post_may_refuse_deletes(): void
    {
        $this->undeleted();
        $this->configurePost('{"editing":{"allow_delete":false}}');

        $response = $this->send('comments/delete');

        $this->assertSame(403, $response->status);
        $this->assertEquals((object) ['message' => 'Deleting comments is not allowed for this post.'], $response->body);
        $this->assertSame('1', (string) $this->rowById($this->vars['DELETE_ID'])['visible']);
    }

    public function test_an_edit_shows_in_the_next_thread(): void
    {
        $this->fresh('COMMENT_ID');
        $this->send('posts/thread-guest');

        $this->send('comments/edit');

        $texts = array_column($this->send('posts/thread-guest')->body->comments->list, 'text');
        $this->assertContains('Contract fixture comment (edited)', $texts, 'The post version was bumped.');
    }
}
