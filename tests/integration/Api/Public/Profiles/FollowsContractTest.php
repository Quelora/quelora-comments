<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Profiles;

use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;

/**
 * The follow routes and lists (decision D89; specs/public-api.md §6) against the golden fixtures of
 * `public/profile-v2`, in the order they were recorded, with the counters and lists each step leaves.
 * FollowsContractPersistentCacheTest and FollowsContractDropInCacheTest run the same cases on a persistent object
 * cache, where the profile lists are cached under the profile versions the follows bump.
 */
class FollowsContractTest extends ProfilesTestCase
{
    /**
     * The original's answer to a dismissed suggestion; the plugin has no suggestion engine and no such route.
     */
    private const DISMISS_SUGGESTION = 'profile-v2/dismiss-suggestion';

    public function test_follows_answer_as_recorded(): void
    {
        $one = $this->user1['profile']->id;
        $two = $this->user2['profile']->id;
        // When the follower lists were recorded, user 1's family name had been renamed by the field edit cases.
        $this->db()->update($this->table(TableRegistry::PROFILES), ['family_name' => 'Renamed'], ['_id' => $one]);

        // User 2 approves followers (the default): the follow waits for the approval.
        $this->assertRecorded('profile-v2/follow-request');
        $this->assertRecorded('profile-v2/follow-request-already-sent');
        $this->assertRecorded('profile-v2/follow-self');
        $this->assertSame([0, 0], $this->counts($one, $two));
        $pending = $this->call('GET', '/profile/get', null, $this->user2['token'])['body']['profile']['followRequests'];
        $this->assertCount(1, $pending);
        $this->assertSame(
            ['_id' => $this->user1['profile']->id, 'author' => $this->vars['AUTHOR'], 'name' => 'fixtureone'],
            $pending[0]['requester']
        );
        $asked = $this->call('GET', '/profile/' . $this->vars['AUTHOR_2'] . '/get')['body']['profile'];
        $this->assertFalse($asked['isFollowing']);
        $this->assertTrue($asked['isFollowRequestSent']);

        $this->assertRecorded('profile-v2/follow-approve');
        $this->assertRecorded('profile-v2/follow-approve-not-found');
        $this->assertSame([1, 1], $this->counts($one, $two));
        $this->assertRecorded('profile-v2/follow-already');
        $this->assertRecorded('profile-v2/search-followed');
        $this->assertRecorded('profile-v2/search-follower');
        $this->assertRecorded('profile-v2/mutuals');

        $followed = $this->call('GET', '/profile/' . $this->vars['AUTHOR_2'] . '/get')['body']['profile'];
        $this->assertTrue($followed['isFollowing']);
        $this->assertFalse($followed['isFollowRequestSent']);
        $this->assertSame(1, $followed['counts']['followers']);
        $this->assertSame(['fixtureone'], array_column($followed['followers'], 'name'));
        $own = $this->call('GET', '/profile/get')['body']['profile'];
        $this->assertSame(1, $own['counts']['following']);
        $this->assertSame(['fixturetwo'], array_column($own['following'], 'name'));
        $this->assertTrue($own['following'][0]['isFollowing']);
        $this->assertFalse($own['following'][0]['isFollower']);

        $this->assertRecorded('profile-v2/unfollow');
        $this->assertRecorded('profile-v2/unfollow-not-following');
        $this->assertSame([0, 0], $this->counts($one, $two));
        $this->assertRecorded('profile-v2/cancel-follow-no-request');
        $this->assertRecorded('profile-v2/follow-request-again');
        $this->assertRecorded('profile-v2/cancel-follow');
        $requests = $this->call('GET', '/profile/get', null, $this->user2['token'])['body']['profile'];
        $this->assertSame([], $requests['followRequests']);
        $this->assertSame([0, 0], $this->counts($one, $two));
    }

    public function test_suggestions_are_not_offered(): void
    {
        // The suggestion engine is out of scope (D89): `followers.suggestions` is false and the route is not there.
        $this->assertSame(200, $this->fixture(self::DISMISS_SUGGESTION)->status);
        $this->assertSame(404, $this->send(self::DISMISS_SUGGESTION)->status);
    }

    public function test_without_approval_the_follow_is_stored_at_once(): void
    {
        $this->db()->update(
            $this->table(TableRegistry::PROFILES),
            ['settings_privacy_followerApproval' => 0],
            ['_id' => $this->user2['profile']->id]
        );

        $response = $this->call('POST', '/profile/' . $this->vars['AUTHOR_2'] . '/follow');

        $this->assertSame([
            'status' => 200,
            'body' => [
                'status' => 'ok',
                'message' => 'You are now following this user',
                'requiresApproval' => false,
            ],
        ], $response);
        $this->assertSame([1, 1], $this->counts($this->user1['profile']->id, $this->user2['profile']->id));
        $mutuals = $this->call('GET', '/profile/mutuals', null, $this->user2['token'])['body'];
        $this->assertSame([], $mutuals['result'], 'User 2 does not follow user 1 back.');
    }

    public function test_mutual_follows_are_listed_with_their_relation(): void
    {
        $this->followEachOther();

        $mutuals = $this->call('GET', '/profile/mutuals')['body'];

        $this->assertCount(1, $mutuals['result']);
        $item = $mutuals['result'][0];
        $this->assertSame(
            ['rel_id', '_id', 'author', 'name', 'given_name', 'family_name', 'locale', 'lastActivityDate',
                'isFollowing', 'isFollower', 'isFollowRequestSent', 'online', 'lastSeen'],
            array_keys($item)
        );
        $this->assertSame('fixturetwo', $item['name']);
        $this->assertTrue($item['isFollowing'] && $item['isFollower']);
        $this->assertFalse($mutuals['has_more']);
        $this->assertSame($item['rel_id'], $mutuals['last_id']);
        $this->assertSame([], $this->call('GET', '/profile/mutuals?query=nobody')['body']['result']);
        $this->assertCount(1, $this->call('GET', '/profile/mutuals?query=Second')['body']['result']);
        $this->assertSame(500, $this->call('GET', '/profile/mutuals?query=a%3Bb')['status']);
    }

    public function test_follower_lists_search_names_with_accents_and_page_by_relation(): void
    {
        $this->db()->update(
            $this->table(TableRegistry::PROFILES),
            ['family_name' => 'Fernández'],
            ['_id' => $this->user2['profile']->id]
        );
        $this->followEachOther();
        $base = '/profile/' . $this->vars['AUTHOR'] . '/search?type=followed&query=';

        $accented = $this->call('GET', $base . rawurlencode('Fernández'));
        $plain = $this->call('GET', $base . 'fernandez');

        $this->assertSame(200, $accented['status']);
        $this->assertSame(['fixturetwo'], array_column($accented['body']['result'], 'name'));
        $this->assertSame(['fixturetwo'], array_column($plain['body']['result'], 'name'), 'Accents are ignored.');
        $last = $accented['body']['last_id'];
        $next = $this->call('GET', '/profile/' . $this->vars['AUTHOR'] . '/search?type=followed&lastId=' . $last);
        $this->assertSame([], $next['body']['result']);
    }

    public function test_the_profile_lists_continue_with_the_widgets_cursor_past_the_first_25(): void
    {
        // 30 members follow user 1 and are followed by user 1, the relations in another order than the names.
        $expected = $this->crowd(30);
        $author = $this->vars['AUTHOR'];
        $views = [
            'own' => ['/profile/get', $this->user1['token']],
            'other' => ['/profile/' . $author . '/get', $this->user2['token']],
        ];

        foreach ($views as $view => [$path, $token]) {
            $profile = $this->call('GET', $path, null, $token)['body']['profile'];
            $this->assertSame([30, 30], [$profile['counts']['followers'], $profile['counts']['following']]);
            foreach (['followers' => 'follower', 'following' => 'followed'] as $list => $type) {
                $items = $profile[$list];
                $search = '/profile/' . $author . '/search?type=' . $type . '&query=';
                $first = $this->call('GET', $search, null, $token)['body']['result'];
                $this->assertSame($first, $items, $view . ' ' . $list . ': the first page of the search.');
                $this->assertSame(
                    ['_id', 'author', 'name', 'given_name', 'family_name', 'rel_id', 'isFollowing', 'isFollower',
                        'isFollowRequestSent'],
                    array_keys($items[0])
                );

                // The widget's seed (profile.js renderProfile): the last item's `_id || rel_id || author`, only when
                // the item has a `rel_id`; then each page's `last_id`.
                $last = end($items);
                $this->assertArrayHasKey('rel_id', $last);
                $cursor = $last['_id'] ?? $last['rel_id'] ?? $last['author'];
                $names = array_column($items, 'name');
                for ($pages = 0, $more = true; $more && $pages < 5; ++$pages) {
                    $page = $this->call('GET', $search . '&lastId=' . $cursor, null, $token)['body'];
                    array_push($names, ...array_column($page['result'], 'name'));
                    $more = $page['has_more'];
                    $cursor = $page['last_id'] ?? $cursor;
                }
                $this->assertSame($expected, $names, $view . ' ' . $list . ': every member once, newest first.');
            }
        }
    }

    public function test_likers_carry_the_viewers_relation(): void
    {
        $this->followEachOther();
        $likers = '/comments/likes/' . $this->post->entity . '/comments/' . $this->vars['COMMENT_ID'];

        $likes = $this->call('GET', $likers)['body']['likes'];

        $this->assertSame(['fixturetwo'], array_column($likes, 'name'));
        $this->assertSame(
            [true, true, false],
            [$likes[0]['isFollowing'], $likes[0]['isFollower'], $likes[0]['isFollowRequestSent']]
        );
        $this->switchFollowing(false);
        $this->assertFalse($this->call('GET', $likers)['body']['likes'][0]['isFollowing']);
    }

    public function test_an_unknown_member_is_not_found(): void
    {
        $unknown = '/profile/' . str_repeat('0', 64);
        $notFound = ['status' => 404, 'body' => ['status' => 'ok', 'message' => 'User not found.']];

        // Decision D31: 404 instead of the original's 500 for follow and approve.
        $this->assertSame($notFound, $this->call('POST', $unknown . '/follow'));
        $this->assertSame($notFound, $this->call('DELETE', $unknown . '/follow'));
        $this->assertSame($notFound, $this->call('DELETE', $unknown . '/cancel-follow'));
        $this->assertSame($notFound, $this->call('PATCH', $unknown . '/follow/approve', ['approve' => true]));
    }

    public function test_a_rejected_request_stores_no_follow(): void
    {
        $this->call('POST', '/profile/' . $this->vars['AUTHOR_2'] . '/follow');

        $rejected = $this->call(
            'PATCH',
            '/profile/' . $this->vars['AUTHOR'] . '/follow/approve',
            ['approve' => false],
            $this->user2['token']
        );

        $this->assertSame(['status' => 200, 'body' => ['status' => 'ok', 'message' => 'Request rejected']], $rejected);
        $this->assertSame([0, 0], $this->counts($this->user1['profile']->id, $this->user2['profile']->id));
        $status = $this->db()->get_var($this->db()->prepare(
            'SELECT status FROM %i WHERE profile_id = %s',
            $this->table(TableRegistry::PROFILE_FOLLOW_REQUESTS),
            $this->user1['profile']->id
        ));
        $this->assertSame('rejected', $status);
        $again = $this->call('POST', '/profile/' . $this->vars['AUTHOR_2'] . '/follow')['body'];
        $this->assertSame('Follow request sent', $again['message'], 'A rejected member may ask again.');
    }

    public function test_members_who_blocked_each_other_cannot_follow(): void
    {
        $this->call('POST', '/profile/' . $this->vars['AUTHOR'] . '/block', null, $this->user2['token']);

        $response = $this->call('POST', '/profile/' . $this->vars['AUTHOR_2'] . '/follow');

        $this->assertSame(
            ['status' => 403, 'body' => ['status' => 'error', 'message' => 'You cannot follow this member.']],
            $response
        );
        $this->assertSame(0, $this->rows(TableRegistry::PROFILE_FOLLOW_REQUESTS));
    }

    public function test_blocking_ends_follows_both_ways_and_pending_requests(): void
    {
        $this->followEachOther();
        $this->db()->update(
            $this->table(TableRegistry::PROFILES),
            ['settings_privacy_followerApproval' => 1],
            ['_id' => $this->user1['profile']->id]
        );
        $this->assertSame([2, 2], [$this->rows(TableRegistry::PROFILE_FOLLOWERS), $this->followers()]);

        $blocked = $this->call('POST', '/profile/' . $this->vars['AUTHOR_2'] . '/block');

        $this->assertTrue($blocked['body']['success']);
        $this->assertSame(0, $this->rows(TableRegistry::PROFILE_FOLLOWERS));
        $this->assertSame(0, $this->followers());
        foreach ([$this->user1['profile']->id, $this->user2['profile']->id] as $id) {
            $this->assertSame(0, $this->profileCounter($id, 'followersCount'));
            $this->assertSame(0, $this->profileCounter($id, 'followingCount'));
        }
        $profile = $this->call('GET', '/profile/' . $this->vars['AUTHOR_2'] . '/get')['body']['profile'];
        $this->assertFalse($profile['isFollowing']);
        $this->assertSame([], $profile['followers']);
    }

    public function test_switched_off_the_routes_refuse_and_the_lists_are_empty(): void
    {
        $this->followEachOther();
        $this->switchFollowing(false);
        $refused = [
            'status' => 403,
            'body' => ['status' => 'error', 'message' => 'Following is turned off on this site.'],
        ];
        $member = '/profile/' . $this->vars['AUTHOR_2'];

        $this->assertSame($refused, $this->call('POST', $member . '/follow'));
        $this->assertSame($refused, $this->call('DELETE', $member . '/follow'));
        $this->assertSame($refused, $this->call('DELETE', $member . '/cancel-follow'));
        $this->assertSame($refused, $this->call('PATCH', $member . '/follow/approve', ['approve' => true]));
        $empty = ['status' => 'ok', 'result' => [], 'has_more' => false, 'last_id' => null];
        $this->assertSame($empty, $this->call('GET', '/profile/mutuals')['body']);
        $this->assertSame($empty, $this->call('GET', $member . '/search?type=follower')['body']);
        $profile = $this->call('GET', $member . '/get')['body']['profile'];
        $this->assertFalse($profile['isFollowing']);
        $this->assertSame([[], []], [$profile['followers'], $profile['following']]);
        $this->assertSame([0, 0], [$profile['counts']['followers'], $profile['counts']['following']]);
        $accounts = $this->call('GET', '/profile/search-followers?query=fixturetwo')['body']['result'];
        $this->assertSame(['fixturetwo'], array_column($accounts, 'name'), 'Followed members are found again.');
        $this->assertFalse($accounts[0]['isFollowing']);

        // The relations are kept, and come back with the switch.
        $this->switchFollowing(true);
        $this->assertSame(1, $this->call('GET', $member . '/get')['body']['profile']['counts']['followers']);
        $this->assertSame([], $this->call('GET', '/profile/search-followers?query=fixturetwo')['body']['result']);
    }

    /**
     * Followers and following of the two users, as stored.
     *
     * @return array{int, int} User 1's `followingCount`, user 2's `followersCount`.
     */
    private function counts(string $one, string $two): array
    {
        return [$this->profileCounter($one, 'followingCount'), $this->profileCounter($two, 'followersCount')];
    }

    /**
     * `$count` members who follow user 1 and whom user 1 follows, each relation created a second after the previous
     * one in an order unlike the members' names and ids.
     *
     * @return list<string> The members' names, newest relation first.
     */
    private function crowd(int $count): array
    {
        $one = $this->user1['profile']->id;
        $profiles = new ProfileRepository($this->db(), new TableRegistry($this->db()->prefix), $this->clock);
        $now = SqlDateTime::fromMilliseconds($this->clock->now - 3_600_000);
        $names = [];
        for ($i = 0; $i < $count; ++$i) {
            // With 7 and $count coprime, every slot is taken once.
            $slot = ($i * 7) % $count;
            $name = sprintf('crowd%02d', $i);
            $member = substr(hash('sha256', $name), 0, 24);
            $profiles->insert(new ProfileRecord(
                $member,
                hash('sha256', 'author-' . $name),
                $name,
                $now,
                $now,
                $now,
                $now,
                $now,
                givenName: 'Crowd',
                familyName: 'Member'
            ));
            $second = intdiv($this->clock->now, 1000) - 1000 + $slot;
            foreach ([[$one, $member], [$member, $one]] as $side => [$followed, $follower]) {
                $this->assertNotFalse($this->db()->insert($this->table(TableRegistry::PROFILE_FOLLOWERS), [
                    '_id' => sprintf('%08x%08x%08x', $second, $side, $slot),
                    'profile_id' => $followed,
                    'follower_id' => $follower,
                    'created_at' => SqlDateTime::fromMilliseconds($second * 1000),
                ]));
            }
            $names[$slot] = $name;
        }
        krsort($names);
        $this->addToProfile($one, 'followersCount', $count);
        $this->addToProfile($one, 'followingCount', $count);

        return array_values($names);
    }

    /**
     * Users 1 and 2 follow each other, without approval.
     */
    private function followEachOther(): void
    {
        foreach ([$this->user1['profile']->id, $this->user2['profile']->id] as $id) {
            $this->db()->update(
                $this->table(TableRegistry::PROFILES),
                ['settings_privacy_followerApproval' => 0],
                ['_id' => $id]
            );
        }
        $this->assertSame(200, $this->call('POST', '/profile/' . $this->vars['AUTHOR_2'] . '/follow')['status']);
        $this->assertSame(
            200,
            $this->call('POST', '/profile/' . $this->vars['AUTHOR'] . '/follow', null, $this->user2['token'])['status']
        );
    }

    /**
     * The sum of both users' `followersCount`.
     */
    private function followers(): int
    {
        return $this->profileCounter($this->user1['profile']->id, 'followersCount')
            + $this->profileCounter($this->user2['profile']->id, 'followersCount');
    }

    private function rows(string $base): int
    {
        return (int) $this->db()->get_var($this->db()->prepare('SELECT COUNT(*) FROM %i', $this->table($base)));
    }

    /**
     * Turns following on or off as the settings screen saves it.
     */
    private function switchFollowing(bool $enabled): void
    {
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))
            ->save(['followers' => ['enabled' => $enabled]]);
    }
}
