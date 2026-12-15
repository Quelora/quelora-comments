<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

/**
 * `PUT .../like`, `GET /comments/likes/{entity}` and `GET /comments/likes/{entity}/comments/{commentId}`
 * (specs/public-api.md §5.5, §5.9, §5.10) against the golden fixtures, with the counters checked after every
 * toggle (decision D6). CommentLikesContractPersistentCacheTest runs the same cases on a persistent object cache.
 */
class CommentLikesContractTest extends CommentsTestCase
{
    public function test_likes_toggle_as_recorded(): void
    {
        $this->withoutCommentLikes();
        $user1 = $this->profileCounter($this->user1['profile']->id, 'likesCount');

        $this->assertRecorded('comments/like');
        $this->assertRecorded('comments/like-by-second-user');
        $this->assertRecorded('comments/like-removed');
        $this->assertRecorded('comments/like-reply');

        foreach (['COMMENT_ID', 'REPLY_ID_2'] as $name) {
            $this->assertSame(1, $this->commentCounter($this->vars[$name], 'likesCount'), $name);
            $this->assertSame(1, $this->likesOf($this->vars[$name]), $name);
        }
        $this->assertSame($user1 + 1, $this->profileCounter($this->user1['profile']->id, 'likesCount'));
    }

    public function test_like_errors_answer_as_recorded(): void
    {
        foreach (['like-unauthenticated', 'like-invalid-id', 'like-unknown-entity', 'like-unknown-comment'] as $case) {
            $this->assertRecorded('comments/' . $case);
        }
    }

    public function test_the_batch_like_state_answers_as_recorded(): void
    {
        foreach (
            [
                'likes-batch',
                'likes-batch-invalid-json',
                'likes-batch-not-array',
                'likes-batch-no-valid-ids',
                'likes-without-comment-ids',
            ] as $case
        ) {
            $this->assertRecorded('comments/' . $case);
        }
    }

    public function test_the_likers_list_answers_as_recorded(): void
    {
        foreach (['likes-list', 'likes-list-invalid-id', 'likes-list-unknown-comment'] as $case) {
            $this->assertRecorded('comments/' . $case);
        }
    }

    public function test_the_likers_of_a_comment_on_a_post_that_is_not_public_are_not_listed(): void
    {
        $changes = [['post_status' => 'private'], ['post_status' => 'publish', 'post_password' => 'synthetic']];
        foreach ($changes as $post) {
            wp_update_post(['ID' => (int) $this->post->wpPostId] + $post);

            $response = $this->send('comments/likes-list');

            $this->assertSame(404, $response->status, (string) wp_json_encode($post));
            $this->assertEquals((object) ['message' => 'Comment not found.'], $response->body);
        }
    }

    public function test_the_post_may_refuse_likes(): void
    {
        $this->configurePost('{"interaction":{"allow_likes":false}}');

        $response = $this->send('comments/like');

        $this->assertSame(403, $response->status);
        $this->assertEquals((object) ['message' => 'Likes are not allowed.'], $response->body);
    }

    public function test_a_like_shows_in_the_next_likers_list_and_thread(): void
    {
        $this->withoutCommentLikes();
        $this->assertSame([], $this->send('comments/likes-list')->body->likes);
        $this->send('posts/thread-guest');

        $this->send('comments/like-by-second-user');

        $this->assertCount(1, $this->send('comments/likes-list')->body->likes, 'The post version was bumped.');
        $list = $this->send('posts/thread-guest')->body->comments->list;
        $liked = array_values(array_filter($list, fn (object $c): bool => $c->_id === $this->vars['COMMENT_ID']));
        $this->assertSame(1, $liked[0]->likes);
    }
}
