<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Posts;

use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use WP_REST_Request;
use WP_REST_Response;
use WP_User;

/**
 * Who may list, trash and restore Quelora posts (decision D47, specs/admin-api.md P1, P4, P5): users with
 * `moderate_comments`, whoever wrote the WordPress post. Hiding a post's comments is moderation, not an edit of the
 * post: authors, who cannot moderate comments, are refused even for their own posts.
 */
final class PostListPermissionsTest extends PostRoutesTestCase
{
    public function test_moderators_list_trash_and_restore_any_post(): void
    {
        $author = self::factory()->user->create(['role' => 'author']);
        [, $entity] = $this->publishedPost($author);
        foreach (['administrator', 'editor', 'moderator'] as $role) {
            $this->logInAs($role);

            $this->assertSame(200, $this->call('GET', '/client/posts')->get_status(), $role);
            $this->assertSame(200, $this->send('/client/trash', $entity)->get_status(), $role);
            $this->assertSame(200, $this->call('GET', '/client/posts', null, ['deleted' => 'true'])->get_status());
            $this->assertSame(200, $this->send('/client/restore', $entity)->get_status(), $role);
        }
    }

    public function test_users_who_cannot_moderate_comments_are_refused_even_for_their_own_posts(): void
    {
        foreach (['author', 'contributor', 'subscriber'] as $role) {
            $user = $this->logIn($role);
            [, $entity] = $this->publishedPost($user);

            $this->assertForbidden($this->call('GET', '/client/posts'), $role);
            $this->assertForbidden($this->send('/client/trash', $entity), $role);
            $this->assertSame(PostRecord::STATUS_ACTIVE, $this->posts()->findByEntity($entity)?->deletionStatus);
            $this->posts()->moveToTrash((string) $this->posts()->findByEntity($entity)?->id, null);
            $this->assertForbidden($this->send('/client/restore', $entity), $role);
            $this->assertSame(PostRecord::STATUS_TRASH, $this->posts()->findByEntity($entity)?->deletionStatus);
        }
    }

    public function test_visitors_are_refused_before_any_input_check(): void
    {
        $responses = [
            $this->call('GET', '/client/posts'),
            $this->send('/client/trash', 'nope'),
            $this->send('/client/restore', ''),
        ];
        foreach ($responses as $response) {
            $this->assertSame(401, $response->get_status());
            $this->assertSame('rest_forbidden', $response->get_data()['code'] ?? null);
        }
    }

    public function test_a_moderator_without_the_nonce_is_refused(): void
    {
        $this->logInAs('editor');
        $request = new WP_REST_Request('GET', '/quelora/v1/admin/client/posts');

        $response = rest_do_request($request);

        $this->assertSame(403, $response->get_status());
    }

    /**
     * Logs in a new user of a role; `moderator` is a subscriber given `moderate_comments` alone.
     */
    private function logInAs(string $role): void
    {
        if ('moderator' !== $role) {
            $this->logIn($role);

            return;
        }
        $user = self::factory()->user->create(['role' => 'subscriber']);
        (new WP_User($user))->add_cap('moderate_comments');
        wp_set_current_user($user);
        $this->assertTrue(current_user_can('moderate_comments'));
        $this->assertFalse(current_user_can('edit_posts'));
    }

    private function send(string $path, string $entity): WP_REST_Response
    {
        return $this->call('PATCH', $path, ['entity' => $entity, 'cid' => 'local']);
    }

    private function assertForbidden(WP_REST_Response $response, string $message = ''): void
    {
        $this->assertSame(403, $response->get_status(), $message);
        $this->assertSame('rest_forbidden', $response->get_data()['code'] ?? null, $message);
    }
}
