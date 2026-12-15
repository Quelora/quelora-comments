<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Profiles;

use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Tests\Contract\Harness\ContractAssert;

/**
 * `GET /profile/get`, `GET /profile/{author}/get`, `GET /profile/{mention}/mention` and
 * `GET /profile/following/activities` (specs/public-api.md §6) against the golden fixtures.
 * ProfileReadsContractPersistentCacheTest runs the same cases on a persistent object cache.
 */
class ProfileReadsContractTest extends ProfilesTestCase
{
    public function test_own_profile_answers_as_recorded(): void
    {
        $this->assertRecorded('profile/get-self', [self::class, 'withSettingsIds']);
        $this->assertRecorded('profile/get-self-by-author', [self::class, 'withSettingsIds']);
        $this->assertRecorded('profile/mention-self', [self::class, 'withSettingsIds']);
    }

    public function test_other_profile_answers_as_recorded(): void
    {
        $this->assertRecordedForAnotherMember('profile/get-other');
        $this->assertRecordedForAnotherMember('profile/mention');
        $this->assertRecorded('profile/mention-not-found');
    }

    /**
     * Decision D163: another member's view of a profile leaves out `trust` (moderation reputation) and `lastSeen`,
     * which the original sent and the widget never reads. Everything else is as recorded; were the plugin to send
     * either key again, the comparison reports it as unexpected. The owner's view keeps both (the test above).
     */
    private function assertRecordedForAnotherMember(string $case): void
    {
        $response = $this->send($case);
        $fixture = $this->fixture($case);
        $this->assertInstanceOf(\stdClass::class, $fixture->responseBody->profile ?? null, $case);
        unset($fixture->responseBody->profile->trust, $fixture->responseBody->profile->lastSeen);
        ContractAssert::matches($fixture, $response);
    }

    public function test_the_first_read_creates_the_own_profile(): void
    {
        $userId = self::factory()->user->create(['first_name' => 'New', 'last_name' => 'Member']);
        $token = $this->mint($userId);
        wp_set_current_user(0);

        $response = $this->call('GET', '/profile/get', null, $token);

        $this->assertSame(200, $response['status']);
        $this->assertSame('New', $response['body']['profile']['given_name']);
        $this->assertSame([], $response['body']['profile']['activity']['comments']);
        $this->assertSame([], $response['body']['profile']['suggestions']);
        $this->assertFalse($response['body']['profile']['online']);
    }

    public function test_an_unknown_author_is_not_found(): void
    {
        // Decision D31: 404 instead of the original's 500.
        $response = $this->send('profile/get-unknown-author');

        $this->assertSame(500, $this->fixture('profile/get-unknown-author')->status);
        $this->assertSame(404, $response->status);
        $this->assertEquals((object) ['status' => 'error', 'message' => 'Profile not found.'], $response->body);
    }

    public function test_sessions_are_required(): void
    {
        $this->assertRecorded('profile/get-unauthenticated');

        // Decision D4: an invalid token answers 401 on routes that require a session; the original ran without one.
        $response = $this->send('profile/get-invalid-token', ['Authorization' => 'Bearer not-a-valid-token']);
        $this->assertSame(400, $this->fixture('profile/get-invalid-token')->status);
        $this->assertSame(401, $response->status);
        $this->assertEquals((object) ['message' => 'Invalid or expired token.'], $response->body);
    }

    public function test_activities_answer_as_recorded(): void
    {
        $this->assertRecorded('profile/following-activities');
        $this->assertRecorded('profile/following-activities-since');
        $this->assertRecorded('profile/following-activities-invalid-date');
    }

    public function test_activities_list_what_others_addressed_to_the_member(): void
    {
        $user1 = $this->user1['profile'];
        $user2 = $this->user2['profile'];
        $this->activity('aaaaaaaaaaaaaaaaaaaaaa01', $user2->id, $user1->id, 'reply', -120000);
        $this->activity('aaaaaaaaaaaaaaaaaaaaaa02', $user2->id, $user1->id, 'like', -60000);
        // Neither one's own action nor what is addressed to somebody else is in the feed.
        $this->activity('aaaaaaaaaaaaaaaaaaaaaa03', $user1->id, $user1->id, 'comment', -30000);
        $this->activity('aaaaaaaaaaaaaaaaaaaaaa04', $user1->id, $user2->id, 'like', -30000);

        $feed = $this->call('GET', '/profile/following/activities')['body'];

        $this->assertSame(
            ['aaaaaaaaaaaaaaaaaaaaaa02', 'aaaaaaaaaaaaaaaaaaaaaa01'],
            array_column($feed['activities'], '_id')
        );
        $this->assertSame([
            '_id' => 'aaaaaaaaaaaaaaaaaaaaaa02',
            'action_type' => 'like',
            'author' => ['author_username' => 'fixturetwo', 'author' => $user2->author],
            'entity' => [
                'type' => 'like',
                'id' => $user1->id,
                'preview' => 'Contract fixture comment',
                'author' => $user1->author,
            ],
            'created_at' => $feed['activities'][0]['created_at'],
            'references' => [
                'profileId' => null,
                'replyId' => null,
                'commentId' => $this->vars['COMMENT_ID'],
                'entity' => $this->post->entity,
            ],
        ], $feed['activities'][0]);
        $this->assertSame($feed['activities'][1]['created_at'], $feed['lastActivityTime']);

        $older = $this->call(
            'GET',
            '/profile/following/activities?lastActivityTime=' . $feed['activities'][0]['created_at']
        );
        $this->assertSame(['aaaaaaaaaaaaaaaaaaaaaa01'], array_column($older['body']['activities'], '_id'));
        $newer = $this->call(
            'GET',
            '/profile/following/activities?since=' . $feed['activities'][1]['created_at']
            . '&lastActivityTime=' . $feed['activities'][1]['created_at']
        );
        $this->assertSame(['aaaaaaaaaaaaaaaaaaaaaa02'], array_column($newer['body']['activities'], '_id'));
    }

    public function test_a_member_without_profile_has_no_activities(): void
    {
        $userId = self::factory()->user->create();
        $token = $this->mint($userId);
        wp_set_current_user(0);

        $response = $this->call('GET', '/profile/following/activities', null, $token);

        $this->assertSame(['status' => 'ok', 'activities' => [], 'lastActivityTime' => null], $response['body']);
    }

    /**
     * Stores an activity row, `$offset` milliseconds from now.
     */
    private function activity(string $id, string $actorId, string $recipientId, string $type, int $offset): void
    {
        $actor = $actorId === $this->user1['profile']->id ? $this->user1['profile'] : $this->user2['profile'];
        $recipient = $recipientId === $this->user1['profile']->id ? $this->user1['profile'] : $this->user2['profile'];
        $this->assertNotFalse($this->db()->insert($this->table(TableRegistry::ACTIVITIES), [
            '_id' => $id,
            'author' => $actor->author,
            'target_profile_id' => $recipient->id,
            'profile_id' => $actor->id,
            'author_username' => $actor->name,
            'action_type' => $type,
            'target_type' => $type,
            'target_id' => $recipient->id,
            'target_preview' => 'Contract fixture comment',
            'target_author' => $recipient->author,
            'created_at' => SqlDateTime::fromMilliseconds($this->clock->now + $offset),
            'references_commentId' => $this->vars['COMMENT_ID'],
            'references_entity' => $this->post->entity,
        ]));
    }
}
