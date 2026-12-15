<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Infrastructure\Database\TableRegistry;

/**
 * The activity rows of the comment writes (decision D7, specs/services.md §14, specs/data-model.md §8.3): the
 * recipient owns each row and is its target. Post authors hear of new comments (decision D67); nobody hears of their
 * own actions, and a member who blocked the actor hears nothing from them.
 */
final class CommentActivitiesTest extends CommentsTestCase
{
    public function test_a_comment_records_the_actors_own_row_and_tells_the_post_author(): void
    {
        $this->authorPost($this->user1['userId']);

        $id = (string) $this->send('comments/create-by-second-user')->body->comment->_id;

        $references = [
            'references_entity' => $this->post->entity,
            'references_commentId' => $id,
            'references_replyId' => null,
        ];
        $this->assertSame([
            $this->row('comment', $this->user2, $this->user2, 'post', 'Contract fixture post', $references),
            $this->row('comment', $this->user2, $this->user1, 'post', 'Contract fixture post', $references),
        ], $this->activities());
    }

    public function test_the_post_author_is_not_told_of_their_own_comment(): void
    {
        $this->authorPost($this->user1['userId']);

        $this->send('comments/create');

        $this->assertSame(['comment'], array_column($this->activities(), 'action_type'));
    }

    public function test_a_reply_tells_the_parents_author(): void
    {
        $id = (string) $this->send('comments/reply-by-second-user')->body->comment->_id;

        $this->assertSame([
            $this->row('reply', $this->user2, $this->user1, 'reply', 'Contract fixture comment (edited)', [
                'references_entity' => $this->post->entity,
                'references_commentId' => $this->vars['COMMENT_ID'],
                'references_replyId' => $id,
            ]),
        ], $this->activities());
    }

    public function test_replying_to_oneself_records_nothing(): void
    {
        $this->send('comments/reply');

        $this->assertSame([], $this->activities());
    }

    public function test_a_like_tells_the_comments_author(): void
    {
        $this->dispatch(
            'PUT',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars['REPLY_ID'] . '/like',
            ['Authorization' => 'Bearer ' . $this->user2['token']]
        );

        // For a reply, `commentId` is the thread's root and `replyId` the reply.
        $this->assertSame([
            $this->row('like', $this->user2, $this->user1, 'like', 'Contract fixture reply', [
                'references_entity' => $this->post->entity,
                'references_commentId' => $this->vars['COMMENT_ID'],
                'references_replyId' => $this->vars['REPLY_ID'],
            ]),
        ], $this->activities());
    }

    public function test_removing_a_like_or_liking_oneself_records_nothing(): void
    {
        $this->withoutCommentLikes();
        $this->send('comments/like');
        $this->send('comments/like-removed');

        $this->assertSame([], $this->activities());
    }

    public function test_mentions_are_recorded_once_per_member(): void
    {
        $text = 'Hola @fixturetwo y @fixturetwo otra vez, @nadie y @fixtureone';
        $response = $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment',
            ['Authorization' => 'Bearer ' . $this->user1['token']],
            ['text' => $text]
        );
        $id = (string) $this->body($response)['comment']['_id'];

        $references = [
            'references_entity' => $this->post->entity,
            'references_commentId' => $id,
            'references_replyId' => null,
        ];
        // The author mentioning themselves and an unknown name are skipped; the preview is cut at 50 characters.
        $this->assertSame([
            $this->row('comment', $this->user1, $this->user1, 'post', 'Contract fixture post', $references),
            $this->row('mention', $this->user1, $this->user2, 'comment', mb_substr($text, 0, 50) . '...', $references),
        ], $this->activities());
    }

    public function test_a_member_who_blocked_the_actor_hears_nothing(): void
    {
        $this->db()->insert($this->table(TableRegistry::PROFILE_BLOCKS), [
            '_id' => str_repeat('b', 24),
            'blocker_id' => $this->user1['profile']->id,
            'blocked_id' => $this->user2['profile']->id,
            'blocked_author' => $this->user2['profile']->author,
            'created_at' => '2026-12-01 00:00:00.000',
        ]);

        $this->send('comments/reply-by-second-user');

        $this->assertSame([], $this->activities());
    }

    /**
     * Makes the scenario's post written by a WordPress user.
     */
    private function authorPost(int $userId): void
    {
        wp_update_post(['ID' => (int) $this->post->wpPostId, 'post_author' => $userId]);
    }

    /**
     * An expected activity row.
     *
     * @param array{profile: \Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord} $actor
     * @param array{profile: \Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord} $recipient
     * @param array<string, string|null>                                                              $references
     * @return array<string, mixed>
     */
    private function row(
        string $action,
        array $actor,
        array $recipient,
        string $targetType,
        string $preview,
        array $references
    ): array {
        return [
            'action_type' => $action,
            'profile_id' => $actor['profile']->id,
            'target_profile_id' => $recipient['profile']->id,
            'target_type' => $targetType,
            'target_id' => $recipient['profile']->id,
            'target_author' => $recipient['profile']->author,
            'target_preview' => $preview,
        ] + $references;
    }
}
