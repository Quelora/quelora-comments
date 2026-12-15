<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Infrastructure\Database\TableRegistry;
use stdClass;

/**
 * Deleting comments: a deleted comment with replies stays as a placeholder (decision D28), and the counters match
 * the rows after every write (decision D6).
 */
final class DeletedCommentsTest extends CommentsTestCase
{
    /**
     * Profile `commentsCount` minus the profile's visible rows, per profile id, before the writes. The scenario's
     * counters are fixture values, so the writes must keep this difference, not make it zero.
     *
     * @var array<string, int>
     */
    private array $offsets = [];

    public function test_a_deleted_comment_with_replies_stays_as_a_placeholder(): void
    {
        $this->send('posts/thread-guest');

        $this->delete('COMMENT_ID', $this->user1['token']);

        $placeholder = $this->threadItem('COMMENT_ID');
        $this->assertNotNull($placeholder, 'Still listed.');
        $this->assertFalse($placeholder->visible);
        $this->assertSame('This comment was removed.', $placeholder->text);
        $this->assertEquals(new stdClass(), $placeholder->profile);
        $this->assertFalse(property_exists($placeholder, 'author'), 'No author.');
        $this->assertSame(2, $placeholder->repliesCount);

        $replies = $this->dispatch('GET', '/posts/' . $this->post->entity . '/replies/' . $this->vars['COMMENT_ID']);
        $this->assertSame(200, $replies->get_status());
        $this->assertCount(2, $this->body($replies)['comments']['list']);
        $nested = $this->dispatch(
            'GET',
            '/posts/' . $this->post->entity . '/nested?commentId=' . $this->vars['COMMENT_ID']
        );
        $this->assertSame(200, $nested->get_status());
    }

    public function test_a_deleted_comment_without_replies_leaves_the_thread(): void
    {
        $this->delete('COMMENT_ID_2', $this->user2['token']);

        $this->assertNull($this->threadItem('COMMENT_ID_2'));
    }

    public function test_the_placeholder_goes_with_its_last_reply(): void
    {
        $this->delete('COMMENT_ID', $this->user1['token']);
        $this->delete('NESTED_REPLY_ID', $this->user1['token']);
        $this->delete('REPLY_ID', $this->user1['token']);
        $this->assertNotNull($this->threadItem('COMMENT_ID'), 'REPLY_ID_2 is still there.');

        $this->delete('REPLY_ID_2', $this->user2['token']);

        $this->assertNull($this->threadItem('COMMENT_ID'));
        $this->assertSame(1, $this->postComments(), 'Only COMMENT_ID_2 is left.');
    }

    public function test_the_counters_match_the_rows_after_every_write(): void
    {
        $this->withoutCommentLikes();
        foreach ([$this->user1, $this->user2] as $user) {
            $id = $user['profile']->id;
            $this->offsets[$id] = $this->profileCounter($id, 'commentsCount') - $this->visibleBy($id);
        }
        $user1 = ['Authorization' => 'Bearer ' . $this->user1['token']];
        $user2 = ['Authorization' => 'Bearer ' . $this->user2['token']];
        $base = '/comments/' . $this->post->entity . '/comment';

        $comment = (string) $this->body($this->dispatch('POST', $base, $user1, ['text' => 'Nuevo']))['comment']['_id'];
        $this->assertCounters();
        $reply = (string) $this->body(
            $this->dispatch('POST', $base . '/' . $comment . '/reply', $user2, ['text' => 'Respuesta'])
        )['comment']['_id'];
        $this->assertCounters();
        $this->assertSame(1, $this->commentCounter($comment, 'repliesCount'));
        foreach ([$user1, $user2, $user1] as $liker) {
            $this->dispatch('PUT', $base . '/' . $reply . '/like', $liker);
            $this->assertSame($this->likesOf($reply), $this->commentCounter($reply, 'likesCount'));
        }
        $this->dispatch('DELETE', $base . '/' . $reply . '/delete', $user2);
        $this->assertCounters();
        $this->assertSame(0, $this->commentCounter($comment, 'repliesCount'));
        $this->dispatch('DELETE', $base . '/' . $comment . '/delete', $user1);
        $this->assertCounters();
    }

    /**
     * Post and profile comment counters follow the visible rows (decision D6).
     */
    private function assertCounters(): void
    {
        $this->assertSame($this->visibleComments(), $this->postComments(), 'post commentCount');
        foreach ($this->offsets as $id => $offset) {
            $this->assertSame($offset, $this->profileCounter($id, 'commentsCount') - $this->visibleBy($id), $id);
        }
    }

    /**
     * Number of visible comments and replies of a profile.
     */
    private function visibleBy(string $profileId): int
    {
        return (int) $this->db()->get_var(
            $this->db()->prepare(
                'SELECT COUNT(*) FROM %i WHERE profile_id = %s AND visible = 1',
                $this->table(TableRegistry::COMMENTS),
                $profileId
            )
        );
    }

    /**
     * Deletes a scenario comment as its author.
     */
    private function delete(string $name, string $token): void
    {
        $response = $this->dispatch(
            'DELETE',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars[$name] . '/delete',
            ['Authorization' => 'Bearer ' . $token]
        );
        $this->assertSame(200, $response->get_status(), $name);
    }

    /**
     * A scenario comment as the guest thread lists it, or null.
     */
    private function threadItem(string $name): ?object
    {
        foreach ($this->send('posts/thread-guest')->body->comments->list as $item) {
            if ($item->_id === $this->vars[$name]) {
                return $item;
            }
        }

        return null;
    }
}
