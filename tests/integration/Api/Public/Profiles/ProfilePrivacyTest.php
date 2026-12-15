<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Profiles;

use Quelora\Comments\Infrastructure\Database\TableRegistry;

/**
 * What members see of each other (decision D31) and what a ban stops (decision D27).
 */
final class ProfilePrivacyTest extends ProfilesTestCase
{
    public function test_onlyme_hides_activity_and_bookmarks_from_others(): void
    {
        $this->showActivity($this->user1['profile']->id, 'onlyme');

        $seen = $this->call('GET', '/profile/' . $this->vars['AUTHOR'] . '/get', null, $this->user2['token']);
        $own = $this->call('GET', '/profile/get');

        $this->assertSame('private', $seen['body']['profile']['visibility']);
        $this->assertArrayNotHasKey('activity', $seen['body']['profile']);
        $this->assertSame([], $seen['body']['profile']['bookmarks']);
        $this->assertSame(4, $seen['body']['profile']['counts']['comments']);
        $this->assertCount(3, $own['body']['profile']['activity']['comments']);
        $this->assertCount(1, $own['body']['profile']['bookmarks']);
        foreach (['comments', 'likes', 'shares', 'bookmarks'] as $type) {
            $this->assertSame(
                ['status' => 403, 'body' => ['status' => 'error', 'message' => 'Activity is private']],
                $this->call(
                    'GET',
                    '/profile/' . $this->vars['AUTHOR'] . '/search?type=' . $type,
                    null,
                    $this->user2['token']
                ),
                $type
            );
        }
        $ownSearch = $this->call('GET', '/profile/' . $this->vars['AUTHOR'] . '/search?type=likes');
        $this->assertSame(200, $ownSearch['status']);
    }

    public function test_followers_only_hides_activity_until_followers_exist(): void
    {
        $this->showActivity($this->user1['profile']->id, 'followers');

        $seen = $this->call('GET', '/profile/fixtureone/mention', null, $this->user2['token']);

        $this->assertSame('public', $seen['body']['profile']['visibility']);
        $this->assertArrayNotHasKey('activity', $seen['body']['profile']);
        $this->assertSame([], $seen['body']['profile']['bookmarks']);
    }

    public function test_only_the_owner_sees_whom_they_blocked(): void
    {
        $this->call('POST', '/profile/' . $this->vars['AUTHOR'] . '/block', null, $this->user2['token']);

        $own = $this->call('GET', '/profile/get', null, $this->user2['token']);
        $seen = $this->call('GET', '/profile/' . $this->vars['AUTHOR_2'] . '/get');
        $search = $this->call('GET', '/profile/' . $this->vars['AUTHOR_2'] . '/search?type=blocked');

        $this->assertSame(['fixtureone'], array_column($own['body']['profile']['blocked'], 'name'));
        $this->assertSame([], $seen['body']['profile']['blocked']);
        $this->assertSame(['status' => 'ok', 'result' => [], 'has_more' => false], $search['body']);
    }

    public function test_e_mail_addresses_are_never_sent(): void
    {
        foreach ([$this->user1, $this->user2] as $user) {
            $this->db()->update(
                $this->table(TableRegistry::PROFILES),
                ['email' => 'member' . $user['userId'] . '@example.test'],
                ['_id' => $user['profile']->id]
            );
        }

        $bodies = [
            $this->call('GET', '/profile/get'),
            $this->call('GET', '/profile/' . $this->vars['AUTHOR_2'] . '/get'),
            $this->call('GET', '/profile/fixturetwo/mention'),
            $this->call('GET', '/profile/search-followers?query=fixture'),
            $this->call('GET', '/profile/' . $this->vars['AUTHOR_2'] . '/search?type=likes'),
            $this->call('PATCH', '/profile/update-fields', ['family_name' => 'Changed']),
        ];

        foreach ($bodies as $response) {
            $this->assertSame(200, $response['status']);
            $this->assertStringNotContainsString('@example.test', (string) wp_json_encode($response['body']));
        }
    }

    public function test_a_banned_member_cannot_change_their_profile_or_report(): void
    {
        $this->ban($this->user1['profile']->id);
        $suspended = ['status' => 403, 'body' => ['message' => 'Your account has been suspended.']];

        $this->assertSame($suspended, $this->call('PATCH', '/profile/update-fields', ['name' => 'othername']));
        $this->assertSame(
            $suspended,
            $this->call('POST', '/profile/' . $this->vars['AUTHOR_2'] . '/report', ['reason' => 'spam'])
        );
        // Private and protective actions stay available.
        $this->assertSame(
            200,
            $this->call('PATCH', '/profile/settings', ['key' => 'notifications.web', 'value' => false])['status']
        );
        $this->assertSame(200, $this->call('POST', '/profile/' . $this->post->entity . '/bookmark')['status']);
        $this->assertSame(200, $this->call('POST', '/profile/' . $this->vars['AUTHOR_2'] . '/block')['status']);
        $this->assertSame('fixtureone', $this->stored('name'));
    }

    public function test_reports_and_blocks_of_oneself_are_refused_whatever_the_author(): void
    {
        // A profile imported from the cloud keeps an author that is not derived from the user id.
        $imported = str_repeat('ab', 32);
        $this->db()->update(
            $this->table(TableRegistry::PROFILES),
            ['author' => $imported],
            ['_id' => $this->user1['profile']->id]
        );

        $this->assertSame(
            ['status' => 400, 'body' => ['success' => false, 'message' => 'Cannot block yourself.']],
            $this->call('POST', '/profile/' . $imported . '/block')
        );
        $this->assertSame(
            ['status' => 400, 'body' => ['message' => 'Cannot report yourself.']],
            $this->call('POST', '/profile/' . $imported . '/report', ['reason' => 'spam'])
        );
        $own = $this->call('GET', '/profile/' . $imported . '/get');
        $this->assertArrayHasKey('settings', $own['body']['profile']);
    }

    /**
     * A column of user 1's stored profile.
     */
    private function stored(string $column): string
    {
        return (string) $this->db()->get_var(
            $this->db()->prepare(
                'SELECT %i FROM %i WHERE _id = %s',
                $column,
                $this->table(TableRegistry::PROFILES),
                $this->user1['profile']->id
            )
        );
    }
}
