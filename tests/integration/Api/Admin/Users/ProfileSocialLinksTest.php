<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Users;

use Quelora\Comments\Domain\Profiles\Social\SocialAccounts;
use Quelora\Comments\Domain\Profiles\Social\SocialAccountStore;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Integration\Api\Admin\Moderation\ModerationTestCase;
use WP_REST_Response;

/**
 * A moderator clears a member's social accounts from the admin app (decision D145, plan specs/social-accounts.md
 * §6.3): `DELETE /client/users/{author}/social-links`.
 */
final class ProfileSocialLinksTest extends ModerationTestCase
{
    private SocialAccountStore $store;

    public function set_up(): void
    {
        parent::set_up();
        $this->store = new SocialAccountStore();
        $this->store->save(
            $this->user2['userId'],
            new SocialAccounts(['x' => 'qlspamlinks', 'whatsapp' => '5491155550102'])
        );
    }

    public function test_a_moderator_clears_every_account_without_banning(): void
    {
        foreach (['administrator', 'editor', 'moderator'] as $role) {
            $this->store->save($this->user2['userId'], new SocialAccounts(['x' => 'qlspamlinks'], 'everyone'));

            $response = $this->clear($this->vars['AUTHOR_2'], $role);

            $this->assertSame(200, $response->get_status(), $role);
            $this->assertSame(['success' => true, 'message' => 'Profile links cleared'], $response->get_data());
            $this->assertFalse(get_user_option(SocialAccountStore::OPTION, $this->user2['userId']), $role);
        }
        $this->assertFalse($this->isBanned($this->user2['profile']->id));
        $this->assertSame(200, $this->clear($this->vars['AUTHOR_2'])->get_status(), 'Idempotent.');
    }

    public function test_users_who_cannot_moderate_comments_are_refused(): void
    {
        foreach (['author', 'contributor', 'subscriber', 'guest'] as $role) {
            $response = $this->clear($this->vars['AUTHOR_2'], $role);

            $this->assertContains($response->get_status(), [401, 403], $role);
        }
        $this->assertSame('qlspamlinks', $this->store->read($this->user2['userId'])->accounts['x'] ?? null);
    }

    public function test_the_site_and_the_member_are_checked(): void
    {
        $path = '/client/users/' . $this->vars['AUTHOR_2'] . '/social-links';
        $denied = $this->admin('DELETE', $path, ['cid' => 'QU-ABCDEFGH-IJKLM']);
        $this->assertSame(403, $denied->get_status());

        $unknown = $this->clear(str_repeat('f0', 32));
        $this->assertSame(404, $unknown->get_status());
        $this->assertSame('Profile not found', $unknown->get_data()['error'] ?? null);
        $this->assertFalse($this->store->read($this->user2['userId'])->isEmpty());
    }

    public function test_cloud_mode_answers_locally(): void
    {
        update_option(OptionNames::MODE, 'cloud');

        $this->assertSame(200, $this->clear($this->vars['AUTHOR_2'])->get_status());
        $this->assertTrue($this->store->read($this->user2['userId'])->isEmpty());
    }

    private function clear(string $author, ?string $role = null): WP_REST_Response
    {
        return $this->admin('DELETE', '/client/users/' . $author . '/social-links', ['cid' => self::CID], null, $role);
    }
}
