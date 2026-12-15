<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository;

use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;

/**
 * Covers `quelora_activities`: storage and the version 1 feed query (§8).
 */
final class ActivityRepositoryTest extends RepositoryTestCase
{
    public function test_an_activity_round_trips(): void
    {
        $alice = $this->makeProfile('alice');
        $bob = $this->makeProfile('bob');
        $activity = new ActivityRecord(
            id: $this->ids->generate(),
            author: $alice->author,
            targetProfileId: $bob->id,
            profileId: $alice->id,
            authorUsername: $alice->name,
            actionType: 'reply',
            createdAt: '2026-12-05 00:00:00.321',
            picture: 'data:image/webp;base64,AAAA',
            targetType: 'reply',
            targetId: $bob->id,
            targetPreview: 'Ünïcode preview...',
            targetAuthor: $bob->author,
            referencesReplyId: $this->ids->generate(),
            referencesCommentId: $this->ids->generate(),
            referencesEntity: $this->ids->generate()
        );
        $this->activities()->insert($activity);

        $this->assertEquals($activity, $this->activities()->findById($activity->id));
    }

    public function test_the_primary_key_is_unique(): void
    {
        $alice = $this->makeProfile('alice');
        $activity = $this->activity($alice, $alice);
        $this->activities()->insert($activity);

        try {
            $this->activities()->insert($activity);
            $this->fail('Expected a duplicate.');
        } catch (DuplicateRow $duplicate) {
            $this->assertSame('PRIMARY', $duplicate->key());
        }
    }

    public function test_the_feed_holds_recent_activities_of_others_addressed_to_me(): void
    {
        $me = $this->makeProfile('myself');
        $alice = $this->makeProfile('alice');
        $bob = $this->makeProfile('bob');
        $expired = $this->activity($alice, $me);
        $this->activities()->insert($expired);
        $this->clock->advance(1000);
        $mine = $this->activity($me, $me);
        $this->activities()->insert($mine);
        $forBob = $this->activity($alice, $bob);
        $this->activities()->insert($forBob);
        $older = $this->activity($alice, $me);
        $this->activities()->insert($older);
        $this->clock->advance(1000);
        $newer = $this->activity($bob, $me);
        $this->activities()->insert($newer);
        $this->clock->advance(ActivityRepository::RETENTION_MS - 1000);

        $feed = $this->activities()->feed($me->id);

        $this->assertSame([$newer->id, $older->id], array_map(fn (ActivityRecord $a): string => $a->id, $feed));
        $this->assertCount(1, $this->activities()->feed($me->id, false, 1));
    }

    private function activity(ProfileRecord $actor, ProfileRecord $target): ActivityRecord
    {
        return new ActivityRecord(
            $this->ids->generate(),
            $actor->author,
            $target->id,
            $actor->id,
            $actor->name,
            'like',
            $this->now()
        );
    }
}
