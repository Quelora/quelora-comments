<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Stats;

/**
 * Who may read the statistics (decision D47, specs/admin-api.md T1–T4): users with `moderate_comments` only, for the
 * site's pseudo-cid only (§0.3).
 */
final class StatsPermissionsTest extends StatsTestCase
{
    public function test_moderators_read_every_figure(): void
    {
        foreach (['administrator', 'editor', 'moderator'] as $role) {
            foreach ($this->paths() as $path) {
                $response = $this->admin('GET', $path, ['cid' => self::CID], null, $role);

                $this->assertSame(200, $response->get_status(), $role . ' ' . $path);
                $this->assertTrue($response->get_data()['success'], $role . ' ' . $path);
            }
        }
    }

    public function test_users_who_cannot_moderate_comments_are_refused(): void
    {
        foreach (['author', 'contributor', 'subscriber'] as $role) {
            foreach ($this->paths() as $path) {
                $response = $this->admin('GET', $path, ['cid' => self::CID], null, $role);

                $this->assertSame(403, $response->get_status(), $role . ' ' . $path);
                $this->assertSame('rest_forbidden', $response->get_data()['code'] ?? null, $role . ' ' . $path);
            }
        }
    }

    public function test_visitors_are_refused_before_any_input_check(): void
    {
        foreach ([...$this->paths(), '/stats/get/post/not-an-id'] as $path) {
            $response = $this->admin('GET', $path, [], null, 'guest');

            $this->assertSame(401, $response->get_status(), $path);
            $this->assertSame('rest_forbidden', $response->get_data()['code'] ?? null, $path);
        }
    }

    public function test_a_moderator_without_the_nonce_is_refused(): void
    {
        foreach ($this->paths() as $path) {
            $response = $this->admin('GET', $path, ['cid' => self::CID], null, 'editor', self::NO_NONCE);

            $this->assertSame(403, $response->get_status(), $path);
        }
    }

    public function test_another_cid_is_refused_and_all_or_none_names_the_site(): void
    {
        foreach ($this->paths() as $path) {
            $refused = $this->admin('GET', $path, ['cid' => 'QU-ABCDEFGH-IJKLM'], null, 'moderator');
            $all = $this->admin('GET', $path, ['cid' => 'all'], null, 'moderator');
            $none = $this->admin('GET', $path, [], null, 'moderator');

            $this->assertSame(403, $refused->get_status(), $path);
            $this->assertSame(['success' => false, 'error' => 'Access denied'], $refused->get_data(), $path);
            $this->assertSame(200, $all->get_status(), $path);
            $this->assertSame(200, $none->get_status(), $path);
        }
    }

    /**
     * The four routes.
     *
     * @return list<string>
     */
    private function paths(): array
    {
        return [
            '/stats/get',
            '/stats/get/posts/list',
            '/stats/get/post/' . $this->post->entity,
            '/stats/get/moderation-analytics',
        ];
    }
}
