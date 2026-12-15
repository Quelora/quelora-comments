<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository;

use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowEntry;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowRequestRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\TableRegistry;

/**
 * Covers `quelora_profile_followers` and `quelora_profile_follow_requests` (decision D89): follows keep both
 * members' counters equal to the rows, requests are answered once, blocking ends every tie, and the lists page by
 * relation id.
 */
final class FollowRepositoryTest extends RepositoryTestCase
{
    public function test_follow_and_unfollow_keep_both_counters(): void
    {
        $alice = $this->makeProfile('alice');
        $bob = $this->makeProfile('bob');

        $follow = $this->follows()->follow($alice->id, $bob->id);

        $this->assertNotNull($follow);
        $this->assertNull($this->follows()->follow($alice->id, $bob->id), 'A second follow stores nothing.');
        $this->assertSame([1, 1], [
            $this->counter(TableRegistry::PROFILES, 'followingCount', $alice->id),
            $this->counter(TableRegistry::PROFILES, 'followersCount', $bob->id),
        ]);
        $this->assertEquals($follow, $this->follows()->find($alice->id, $bob->id));
        $this->assertNull($this->follows()->find($bob->id, $alice->id));
        $this->assertCountersMatchRecount([], [$alice->id, $bob->id], []);

        $this->assertTrue($this->follows()->unfollow($alice->id, $bob->id));
        $this->assertFalse($this->follows()->unfollow($alice->id, $bob->id));
        $this->assertCountersMatchRecount([], [$alice->id, $bob->id], []);
        $this->assertSame(0, $this->counter(TableRegistry::PROFILES, 'followersCount', $bob->id));
    }

    public function test_a_request_is_answered_once(): void
    {
        $alice = $this->makeProfile('alice');
        $bob = $this->makeProfile('bob');

        $request = $this->follows()->request($alice->id, $bob->id);

        $this->assertNotNull($request);
        $this->assertSame(FollowRequestRecord::PENDING, $request->status);
        $this->assertNull($this->follows()->request($alice->id, $bob->id), 'One pending request at a time.');
        $this->clock->advance(1000);
        $approved = $this->follows()->answer($alice->id, $bob->id, true);
        $this->assertNotNull($approved);
        $this->assertSame(FollowRequestRecord::APPROVED, $approved->status);
        $this->assertNotNull($approved->respondedAt);
        $this->assertNull($this->follows()->answer($alice->id, $bob->id, false), 'Nothing is pending any more.');
        $this->assertNotNull($this->follows()->find($alice->id, $bob->id));
        $this->assertCountersMatchRecount([], [$alice->id, $bob->id], []);

        $this->assertNotNull($this->follows()->request($bob->id, $alice->id));
        $this->assertTrue($this->follows()->cancelRequest($bob->id, $alice->id));
        $this->assertFalse($this->follows()->cancelRequest($bob->id, $alice->id));
        $this->assertNull($this->follows()->pendingRequest($bob->id, $alice->id));
    }

    public function test_remove_between_ends_follows_and_requests_both_ways(): void
    {
        $alice = $this->makeProfile('alice');
        $bob = $this->makeProfile('bob');
        $carol = $this->makeProfile('carol');
        $this->follows()->follow($alice->id, $bob->id);
        $this->follows()->follow($bob->id, $alice->id);
        $this->follows()->follow($carol->id, $bob->id);
        $this->follows()->request($bob->id, $carol->id);
        $this->follows()->request($alice->id, $carol->id);
        $this->follows()->request($carol->id, $alice->id);

        $this->assertTrue($this->follows()->removeBetween($bob->id, $alice->id));
        $this->assertTrue($this->follows()->removeBetween($alice->id, $carol->id));
        $this->assertFalse($this->follows()->removeBetween($alice->id, $carol->id));

        $this->assertNull($this->follows()->find($alice->id, $bob->id));
        $this->assertNull($this->follows()->find($bob->id, $alice->id));
        $this->assertNotNull($this->follows()->find($carol->id, $bob->id), 'Other members keep their follows.');
        $this->assertNotNull($this->follows()->pendingRequest($bob->id, $carol->id));
        $this->assertNull($this->follows()->pendingRequest($alice->id, $carol->id));
        $this->assertNull($this->follows()->pendingRequest($carol->id, $alice->id));
        $this->assertCountersMatchRecount([], [$alice->id, $bob->id, $carol->id], []);
    }

    public function test_relations_read_every_flag_of_a_viewer_at_once(): void
    {
        $me = $this->makeProfile('myself');
        $both = $this->makeProfile('both');
        $asked = $this->makeProfile('asked');
        $fan = $this->makeProfile('fanatic');
        $stranger = $this->makeProfile('stranger');
        $this->follows()->follow($me->id, $both->id);
        $this->follows()->follow($both->id, $me->id);
        $this->follows()->request($me->id, $asked->id);
        $this->follows()->follow($fan->id, $me->id);

        $relations = $this->follows()->relations($me->id, [$both->id, $asked->id, $fan->id, $stranger->id]);

        $this->assertEquals([
            $both->id => ['following' => true, 'follower' => true, 'requested' => false],
            $asked->id => ['following' => false, 'follower' => false, 'requested' => true],
            $fan->id => ['following' => false, 'follower' => true, 'requested' => false],
        ], $relations, 'Members without a tie are left out.');
        $this->assertSame([], $this->follows()->relations($me->id, []));
    }

    public function test_the_lists_page_by_relation_and_search_names_without_accents(): void
    {
        $me = $this->makeProfile('myself');
        $names = [];
        foreach (['anabel', 'lucia', 'pedro'] as $name) {
            $profile = $this->makeProfile($name);
            $this->follows()->follow($profile->id, $me->id);
            $this->clock->advance(1000);
            $names[] = $profile;
        }
        $this->db()->update(
            $this->tables->name(TableRegistry::PROFILES),
            ['given_name' => 'Lucía', 'family_name' => 'Fernández'],
            ['_id' => $names[1]->id]
        );
        $this->follows()->follow($me->id, $names[2]->id);
        $this->follows()->request($names[0]->id, $me->id);

        $first = $this->follows()->pageOf($me->id, 'followers', null, '', 2);
        $rest = $this->follows()->pageOf($me->id, 'followers', $first[1]->relId, '', 2);

        $this->assertSame(['pedro', 'lucia'], self::names($first), 'Newest follow first.');
        $this->assertSame(['anabel'], self::names($rest));
        $this->assertEquals(
            $rest,
            $this->follows()->pageOf($me->id, 'followers', $names[1]->id, '', 2),
            'A member of the list stands for their relation as the cursor.'
        );
        $this->assertSame(['lucia'], self::names($this->follows()->pageOf($me->id, 'followers', null, 'fernandez', 5)));
        $this->assertSame(['lucia'], self::names($this->follows()->pageOf($me->id, 'followers', null, 'LUCÍA', 5)));
        $this->assertSame([], $this->follows()->pageOf($me->id, 'followers', null, 'ñandú', 5));
        $this->assertSame(['pedro'], self::names($this->follows()->pageOf($me->id, 'following', null, '', 5)));
        $this->assertSame(['pedro'], self::names($this->follows()->mutuals($me->id, null, '', 5)));
        $this->assertSame([], $this->follows()->mutuals($me->id, null, 'anabel', 5));

        $firstOf = $this->follows()->firstOf($me->id, 2);
        $this->assertEquals($first, $firstOf['followers'], 'The profile shows the first page.');
        $this->assertSame(['pedro'], self::names($firstOf['following']));
        $this->assertSame(['anabel'], self::names($firstOf['requests']));
    }

    public function test_the_feed_holds_what_followed_members_did_unless_they_hide_it(): void
    {
        $me = $this->makeProfile('myself');
        $friend = $this->makeProfile('friend');
        $hidden = $this->makeProfile('hidden');
        $stranger = $this->makeProfile('stranger');
        $this->follows()->follow($me->id, $friend->id);
        $this->follows()->follow($me->id, $hidden->id);
        $this->db()->update(
            $this->tables->name(TableRegistry::PROFILES),
            ['settings_privacy_showActivity' => 'onlyme'],
            ['_id' => $hidden->id]
        );
        $own = $this->activity($friend, $friend, 'comment');
        $this->clock->advance(1000);
        // What the friend did to others, what the hidden member did and what a stranger did stay out.
        $this->activity($friend, $stranger, 'reply');
        $this->activity($stranger, $friend, 'like');
        $this->activity($hidden, $hidden, 'comment');
        $this->activity($stranger, $stranger, 'comment');
        $this->clock->advance(1000);
        $toMe = $this->activity($stranger, $me, 'like');

        $feed = $this->activities()->feed($me->id, true);

        $this->assertSame([$toMe, $own], array_map(fn (ActivityRecord $a): string => $a->id, $feed));
        $withoutFollowed = $this->activities()->feed($me->id);
        $this->assertSame([$toMe], array_map(fn (ActivityRecord $a): string => $a->id, $withoutFollowed));
    }

    /**
     * @param list<FollowEntry> $entries
     * @return list<string>
     */
    private static function names(array $entries): array
    {
        return array_map(static fn (FollowEntry $entry): string => $entry->profile->name, $entries);
    }

    /**
     * Stores an activity of `actor` addressed to `target` now; returns its id.
     */
    private function activity(ProfileRecord $actor, ProfileRecord $target, string $action): string
    {
        $id = $this->ids->generate();
        $this->activities()->insert(new ActivityRecord(
            id: $id,
            author: $actor->author,
            targetProfileId: $target->id,
            profileId: $actor->id,
            authorUsername: $actor->name,
            actionType: $action,
            createdAt: $this->now(),
            targetType: 'comment',
            targetId: $this->ids->generate(),
            targetPreview: 'Preview',
            targetAuthor: $target->author
        ));

        return $id;
    }
}
