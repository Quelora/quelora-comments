<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Moderation;

use Quelora\Comments\Infrastructure\Database\TableRegistry;
use WP_REST_Response;

/**
 * Who may read a post's comments and the reports, resolve reports, hide and restore comments, ban and unban members,
 * and read the users list and each member's statistics and comments (decision D47, specs/admin-api.md P6, M1–M6,
 * U1–U3): users with `moderate_comments` only. Refused callers change nothing.
 */
final class ModerationPermissionsTest extends ModerationTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        $this->reportScenario();
    }

    public function test_moderators_read_hide_restore_ban_and_unban(): void
    {
        foreach (['administrator', 'editor', 'moderator'] as $role) {
            foreach ($this->routes() as [$method, $path]) {
                $response = $this->admin($method, $path, ['cid' => self::CID], null, $role);

                $this->assertSame(200, $response->get_status(), $role . ' ' . $method . ' ' . $path);
            }
        }
        $this->assertTrue((bool) (int) $this->rowById($this->vars['COMMENT_ID_2'])['visible'], 'Restored.');
        $this->assertFalse($this->isBanned($this->user2['profile']->id), 'Unbanned.');
        $this->assertSame('resolved', $this->reportStatus());
    }

    public function test_users_who_cannot_moderate_comments_are_refused(): void
    {
        foreach (['author', 'contributor', 'subscriber'] as $role) {
            foreach ($this->routes() as [$method, $path]) {
                $response = $this->admin($method, $path, ['cid' => self::CID], null, $role);

                $this->assertForbidden($response, $role . ' ' . $method . ' ' . $path);
                $this->assertTrue((bool) (int) $this->rowById($this->vars['COMMENT_ID_2'])['visible']);
                $this->assertFalse($this->isBanned($this->user2['profile']->id));
                $this->assertSame('pending', $this->reportStatus());
            }
        }
    }

    public function test_visitors_are_refused_before_any_input_check(): void
    {
        $paths = [
            ['GET', '/client/posts/not-an-id/'],
            ['PATCH', '/client/comments/nope/hide'],
            ['PATCH', '/client/comments/nope/unhide'],
            ['PATCH', '/client/users/nobody/ban'],
            ['PATCH', '/client/users/nobody/unban'],
            ['GET', '/client/users'],
            ['GET', '/client/users/nobody/stats'],
            ['GET', '/client/users/nobody/comments-list'],
            ['GET', '/client/reports'],
            ['PATCH', '/client/reports/nope/resolve'],
        ];
        foreach ($paths as [$method, $path]) {
            $response = $this->admin($method, $path, [], null, 'guest');

            $this->assertSame(401, $response->get_status(), $path);
            $this->assertSame('rest_forbidden', $response->get_data()['code'] ?? null, $path);
        }
    }

    public function test_a_moderator_without_the_nonce_is_refused(): void
    {
        foreach ($this->routes() as [$method, $path]) {
            $response = $this->admin($method, $path, ['cid' => self::CID], null, 'editor', self::NO_NONCE);

            $this->assertSame(403, $response->get_status(), $path);
        }
        $this->assertTrue((bool) (int) $this->rowById($this->vars['COMMENT_ID_2'])['visible']);
        $this->assertFalse($this->isBanned($this->user2['profile']->id));
        $this->assertSame('pending', $this->reportStatus());
    }

    /**
     * The routes, in an order that leaves the comment and the member as they were: hide before unhide, ban before
     * unban. Resolving the report last leaves it resolved.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function routes(): array
    {
        $comment = '/client/comments/' . $this->vars['COMMENT_ID_2'];
        $user = '/client/users/' . $this->vars['AUTHOR_2'];

        return [
            ['GET', '/client/posts/' . $this->vars['POST_ID'] . '/'],
            ['PATCH', $comment . '/hide'],
            ['PATCH', $comment . '/unhide'],
            ['PATCH', $user . '/ban'],
            ['PATCH', $user . '/unban'],
            ['GET', '/client/users'],
            ['GET', $user . '/stats'],
            ['GET', $user . '/comments-list'],
            ['GET', '/client/reports'],
            ['PATCH', '/client/reports/' . $this->vars['REPORT_ID'] . '/resolve'],
        ];
    }

    /**
     * The stored status of the report of COMMENT_ID_2.
     */
    private function reportStatus(): string
    {
        return (string) $this->db()->get_var(
            $this->db()->prepare(
                'SELECT status FROM %i WHERE _id = %s',
                $this->table(TableRegistry::REPORTS),
                $this->vars['REPORT_ID']
            )
        );
    }

    private function assertForbidden(WP_REST_Response $response, string $message): void
    {
        $this->assertSame(403, $response->get_status(), $message);
        $this->assertSame('rest_forbidden', $response->get_data()['code'] ?? null, $message);
    }
}
