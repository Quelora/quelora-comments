<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Moderation;

use stdClass;
use WP_REST_Response;

/**
 * What readers and writers see after a moderator acts (specs/admin-api.md M3–M6): a hidden comment leaves the
 * thread, the author's activity, the counters and the moderation view, or stays as a placeholder while it has
 * visible replies (decisions D6, D28); restoring it brings everything back without marking it edited (D52); a
 * banned member writes nothing until unbanned (D27). Every read follows a read of the same page, so a cached copy
 * would show (D70); ModerationEffectsPersistentCacheTest runs the same cases on a persistent object cache.
 */
class ModerationEffectsTest extends ModerationTestCase
{
    public function test_a_hidden_comment_leaves_every_reader_and_comes_back_unedited(): void
    {
        $before = $this->rowById($this->vars['COMMENT_ID_2']);
        $this->assertNotNull($this->threadItem('COMMENT_ID_2'));
        $this->assertContains($this->vars['COMMENT_ID_2'], $this->activityOfUser2());
        $this->assertContains($this->vars['COMMENT_ID_2'], $this->moderationList());
        $this->clock->advance(3600000);

        $this->assertSame(200, $this->moderate('COMMENT_ID_2', 'hide')->get_status());

        $this->assertSame('moderator', $this->rowById($this->vars['COMMENT_ID_2'])['hidden_by'], 'D77.');
        $this->assertNull($this->threadItem('COMMENT_ID_2'));
        $this->assertNotContains($this->vars['COMMENT_ID_2'], $this->activityOfUser2());
        $this->assertSame(1, $this->profileOfUser2()['profile']['counts']['comments']);
        $this->assertNotContains($this->vars['COMMENT_ID_2'], $this->moderationList());
        $this->assertSame($this->visibleComments(), $this->postComments());
        $this->assertSame(4, $this->postComments());

        $this->assertSame(200, $this->moderate('COMMENT_ID_2', 'unhide')->get_status());

        $this->assertNull($this->rowById($this->vars['COMMENT_ID_2'])['hidden_by']);
        $item = $this->threadItem('COMMENT_ID_2');
        $this->assertNotNull($item);
        $this->assertFalse($item->isEdited, 'Restoring is not an edit (decision D52).');
        $this->assertSame($before['updated_at'], $this->rowById($this->vars['COMMENT_ID_2'])['updated_at']);
        $this->assertContains($this->vars['COMMENT_ID_2'], $this->activityOfUser2());
        $this->assertSame(2, $this->profileOfUser2()['profile']['counts']['comments']);
        $this->assertContains($this->vars['COMMENT_ID_2'], $this->moderationList());
        $this->assertSame(5, $this->postComments());
    }

    public function test_a_comment_its_author_deleted_is_never_shown_again(): void
    {
        $this->newRequest();
        $deleted = $this->dispatch(
            'DELETE',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars['COMMENT_ID_2'] . '/delete',
            ['Authorization' => 'Bearer ' . $this->user2['token']]
        );
        $this->assertSame(200, $deleted->get_status());
        $row = $this->rowById($this->vars['COMMENT_ID_2']);
        $this->assertSame('author', $row['hidden_by']);
        $this->assertSame(4, $this->postComments());

        $refused = $this->moderate('COMMENT_ID_2', 'unhide');

        $this->assertSame(409, $refused->get_status(), 'Decision D77.');
        $this->assertSame(['success' => false, 'error' => 'Comment deleted by its author'], $refused->get_data());
        $this->assertSame($row, $this->rowById($this->vars['COMMENT_ID_2']), 'Nothing changed.');
        $this->assertNull($this->threadItem('COMMENT_ID_2'));
        $this->assertSame(4, $this->postComments());
        $this->assertSame(1, $this->profileOfUser2()['profile']['counts']['comments']);

        // A moderator's hide of the deleted comment does not make it the moderator's to undo.
        $this->assertSame(200, $this->moderate('COMMENT_ID_2', 'hide')->get_status());
        $this->assertSame($row, $this->rowById($this->vars['COMMENT_ID_2']));
        $this->assertSame(409, $this->moderate('COMMENT_ID_2', 'unhide')->get_status());
    }

    public function test_a_comment_removed_before_its_origin_was_recorded_counts_as_deleted_by_its_author(): void
    {
        // DELETE_ID is invisible without an origin, as rows written before migration 2 that it did not backfill.
        $row = $this->rowById($this->vars['DELETE_ID']);
        $this->assertNull($row['hidden_by']);

        $this->assertSame(409, $this->moderate('DELETE_ID', 'unhide')->get_status());
        $this->assertSame($row, $this->rowById($this->vars['DELETE_ID']));
    }

    public function test_a_hidden_comment_with_replies_stays_as_a_placeholder(): void
    {
        $this->assertNotNull($this->threadItem('COMMENT_ID'));

        $this->assertSame(200, $this->moderate('COMMENT_ID', 'hide')->get_status());

        $placeholder = $this->threadItem('COMMENT_ID');
        $this->assertNotNull($placeholder, 'Still listed for its replies (decision D28).');
        $this->assertFalse($placeholder->visible);
        $this->assertSame('This comment was removed.', $placeholder->text);
        $this->assertEquals(new stdClass(), $placeholder->profile);
        $this->assertFalse(property_exists($placeholder, 'author'), 'No author.');
        $this->assertSame(2, $placeholder->repliesCount);
        $this->assertCount(2, $this->replies('COMMENT_ID'));
    }

    public function test_a_hidden_reply_leaves_its_parents_replies(): void
    {
        $this->assertContains($this->vars['REPLY_ID'], $this->replies('COMMENT_ID'));

        $this->assertSame(200, $this->moderate('REPLY_ID', 'hide')->get_status());

        $this->assertSame([$this->vars['REPLY_ID_2']], $this->replies('COMMENT_ID'));
        $this->assertSame(1, $this->threadItem('COMMENT_ID')?->repliesCount);

        $this->assertSame(200, $this->moderate('REPLY_ID', 'unhide')->get_status());

        $this->assertCount(2, $this->replies('COMMENT_ID'));
        $this->assertSame(2, $this->threadItem('COMMENT_ID')?->repliesCount);
    }

    public function test_a_banned_member_writes_nothing_until_unbanned(): void
    {
        $user2 = ['Authorization' => 'Bearer ' . $this->user2['token']];
        $base = '/comments/' . $this->post->entity . '/comment';

        $this->assertSame(200, $this->banStatus('ban')->get_status());

        $writes = [
            ['POST', $base, ['text' => 'Nuevo comentario']],
            ['POST', $base . '/' . $this->vars['COMMENT_ID'] . '/reply', ['text' => 'Respuesta']],
            ['PUT', $base . '/' . $this->vars['COMMENT_ID'] . '/like', null],
        ];
        foreach ($writes as [$method, $path, $body]) {
            $this->newRequest();
            $response = $this->dispatch($method, $path, $user2, $body);
            $this->assertSame(403, $response->get_status(), $method . ' ' . $path);
            $this->assertSame('Your account has been suspended.', $this->body($response)['message'] ?? null);
        }
        $this->assertNotNull($this->threadItem('COMMENT_ID_2'), 'A ban hides nothing already written.');
        $this->assertSame(5, $this->postComments());

        $this->assertSame(200, $this->banStatus('unban')->get_status());

        $this->newRequest();
        $this->assertSame(201, $this->dispatch('POST', $base, $user2, ['text' => 'De vuelta'])->get_status());
        $this->assertSame(6, $this->postComments());
    }

    private function moderate(string $name, string $action): WP_REST_Response
    {
        return $this->admin('PATCH', '/client/comments/' . $this->vars[$name] . '/' . $action, ['cid' => self::CID]);
    }

    private function banStatus(string $action): WP_REST_Response
    {
        return $this->admin('PATCH', '/client/users/' . $this->vars['AUTHOR_2'] . '/' . $action, ['cid' => self::CID]);
    }

    /**
     * A scenario comment as the guest thread lists it, or null.
     */
    private function threadItem(string $name): ?object
    {
        $this->newRequest();
        foreach ($this->send('posts/thread-guest')->body->comments->list as $item) {
            if ($item->_id === $this->vars[$name]) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Ids of the replies a guest sees under a scenario comment, oldest first.
     *
     * @return list<string>
     */
    private function replies(string $name): array
    {
        $this->newRequest();
        $response = $this->dispatch(
            'GET',
            '/posts/' . $this->post->entity . '/replies/' . $this->vars[$name] . '?sort=oldest'
        );
        $this->assertSame(200, $response->get_status());

        return array_column($this->body($response)['comments']['list'], '_id');
    }

    /**
     * The second member's profile as the first sees it.
     *
     * @return array<string, mixed>
     */
    private function profileOfUser2(): array
    {
        $this->newRequest();
        $response = $this->dispatch(
            'GET',
            '/profile/' . $this->vars['AUTHOR_2'] . '/get',
            ['Authorization' => 'Bearer ' . $this->user1['token']]
        );
        $this->assertSame(200, $response->get_status());

        return $this->body($response);
    }

    /**
     * Ids of the comments in the second member's activity.
     *
     * @return list<string>
     */
    private function activityOfUser2(): array
    {
        return array_column($this->profileOfUser2()['profile']['activity']['comments'], '_id');
    }

    /**
     * Ids of the comments the moderation view of the post lists (P6).
     *
     * @return list<string>
     */
    private function moderationList(): array
    {
        $response = $this->admin('GET', '/client/posts/' . $this->post->id . '/', ['limit' => '50']);
        $this->assertSame(200, $response->get_status());

        return array_column($response->get_data()['data']['comments'], '_id');
    }
}
