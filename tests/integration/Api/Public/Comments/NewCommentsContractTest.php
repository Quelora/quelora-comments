<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

/**
 * `POST /comments/{entity}/comment` and `.../reply` (specs/public-api.md §5.1, §5.2) against the golden fixtures,
 * with the counters checked after every write (decision D6). NewCommentsContractPersistentCacheTest runs the same
 * cases on a persistent object cache.
 *
 * One difference applies to every created comment and reply: `rankingScore` is the initial hot score with the
 * baseline of decision D90 instead of the recorded 0; withInitialHotScore() checks it and puts the 0 back.
 */
class NewCommentsContractTest extends CommentsTestCase
{
    public function test_comments_are_created_as_recorded(): void
    {
        $posts = $this->postComments();
        $user1 = $this->profileCounter($this->user1['profile']->id, 'commentsCount');
        $user2 = $this->profileCounter($this->user2['profile']->id, 'commentsCount');

        $created = $this->assertRecorded('comments/create', $this->withInitialHotScore());
        $this->assertRecorded('comments/create-by-second-user', $this->withInitialHotScore());
        $this->assertRecorded('comments/create-to-delete', $this->withInitialHotScore());

        $this->assertSame($posts + 3, $this->postComments());
        $this->assertSame($this->visibleComments(), $this->postComments());
        $this->assertSame($user1 + 2, $this->profileCounter($this->user1['profile']->id, 'commentsCount'));
        $this->assertSame($user2 + 1, $this->profileCounter($this->user2['profile']->id, 'commentsCount'));
        $row = $this->rowById((string) $created->body->comment->_id);
        $this->assertSame('Contract fixture comment', $row['text']);
        $this->assertSame($row['_id'], $row['root']);
        $this->assertNull($row['parent']);
    }

    public function test_replies_are_created_as_recorded(): void
    {
        $posts = $this->postComments();
        $replies = $this->commentCounter($this->vars['COMMENT_ID'], 'repliesCount');
        $nested = $this->commentCounter($this->vars['REPLY_ID_2'], 'repliesCount');

        $reply = $this->assertRecorded('comments/reply', $this->withInitialHotScore());
        $this->assertRecorded('comments/reply-by-second-user', $this->withInitialHotScore());
        $this->assertRecorded('comments/reply-nested', $this->withInitialHotScore());

        // Replies count toward the post's total (decision D6).
        $this->assertSame($posts + 3, $this->postComments());
        $this->assertSame($this->visibleComments(), $this->postComments());
        $this->assertSame($replies + 2, $this->commentCounter($this->vars['COMMENT_ID'], 'repliesCount'));
        $this->assertSame($nested + 1, $this->commentCounter($this->vars['REPLY_ID_2'], 'repliesCount'));
        $this->assertSame($this->vars['COMMENT_ID'], $reply->body->comment->root);
    }

    public function test_create_errors_answer_as_recorded(): void
    {
        $posts = $this->postComments();
        foreach (
            [
                'create-missing-client-id',
                'create-unauthenticated',
                'create-empty-text',
                'create-too-long',
                'create-invalid-entity',
                'create-unknown-entity',
            ] as $case
        ) {
            $this->assertRecorded('comments/' . $case);
        }

        $this->assertSame($posts, $this->postComments());
    }

    public function test_reply_errors_answer_as_recorded(): void
    {
        $replies = $this->commentCounter($this->vars['COMMENT_ID'], 'repliesCount');
        foreach (['reply-unknown-parent', 'reply-invalid-id', 'reply-empty-text'] as $case) {
            $this->assertRecorded('comments/' . $case);
        }

        $this->assertSame($replies, $this->commentCounter($this->vars['COMMENT_ID'], 'repliesCount'));
    }

    public function test_an_invalid_token_answers_401(): void
    {
        // Decision D4: the original created a profile without author and failed on the insert (a 500).
        $response = $this->send('comments/create-invalid-token', ['Authorization' => 'Bearer not-a-valid-token']);

        $this->assertSame(500, $this->fixture('comments/create-invalid-token')->status);
        $this->assertSame(401, $response->status);
        $this->assertEquals((object) ['message' => 'Invalid or expired token.'], $response->body);
        $this->assertSame(0, $this->reload($this->post2)->commentCount);
    }

    public function test_a_new_comment_shows_in_the_next_thread(): void
    {
        $before = $this->send('posts/thread-guest')->body;

        $created = $this->send('comments/create')->body->comment;

        $after = $this->send('posts/thread-guest')->body;
        $this->assertNotContains($created->_id, array_column($before->comments->list, '_id'));
        $listed = array_column($after->comments->list, '_id');
        $this->assertContains($created->_id, $listed, 'The post version was bumped.');
    }
}
