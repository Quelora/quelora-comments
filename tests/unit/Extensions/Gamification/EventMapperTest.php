<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Extensions\Gamification;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\Events\EventMember;
use Quelora\Comments\Extensions\Gamification\ActionType;
use Quelora\Comments\Extensions\Gamification\Events\EventMapper;
use Quelora\Comments\Extensions\Gamification\Events\QueuedEvent;

/**
 * What each core domain event records in the gamification queue (specs/gamification.md §4.1, §4.2): one row per
 * member and action type, the subjects that tie revokes to grants, and nothing for members who cannot earn.
 */
final class EventMapperTest extends TestCase
{
    private const EVENT = '650000000000000000000001';
    private const AUTHOR = '650000000000000000000aaa';
    private const OTHER = '650000000000000000000bbb';
    private const COMMENT = '650000000000000000000c01';
    private const PARENT = '650000000000000000000c00';
    private const POST = '650000000000000000000d01';
    private const LIKE = '650000000000000000000e01';
    private const AT = '2026-12-09 10:00:00.000';

    public function testACommentGrantsItsTypeAndAMentionWithTwoIds(): void
    {
        $rows = $this->map(new DomainEvent(
            self::EVENT,
            DomainEvent::COMMENT_CREATED,
            self::AT,
            self::member(self::AUTHOR),
            null,
            self::POST,
            'entity',
            self::COMMENT,
            null,
            [self::OTHER]
        ));

        $this->assertSame(
            [[ActionType::COMMENT_CREATED, 'grant'], [ActionType::USER_MENTIONED, 'grant']],
            self::kinds($rows)
        );
        $this->assertSame(self::EVENT, $rows[0]->id);
        $this->assertSame(substr(hash('sha256', self::EVENT . '|USER_MENTIONED'), 0, 24), $rows[1]->id);
        $this->assertSame(QueuedEvent::subjectKey(ActionType::COMMENT_CREATED, self::COMMENT), $rows[0]->subjectKey);
        $this->assertSame(self::COMMENT, $rows[0]->referenceId);
        $this->assertSame(self::AUTHOR, $rows[1]->profileId);
        $this->assertSame(self::AT, $rows[1]->occurredAt);
        $this->assertEquals($rows, $this->map(new DomainEvent(
            self::EVENT,
            DomainEvent::COMMENT_CREATED,
            self::AT,
            self::member(self::AUTHOR),
            null,
            self::POST,
            'entity',
            self::COMMENT,
            null,
            [self::OTHER]
        )), 'The same event gives the same rows.');
    }

    public function testAReplyIsReplyCreatedAndItsRemovalRevokesBothTypes(): void
    {
        $reply = $this->map($this->comment(DomainEvent::COMMENT_CREATED, self::PARENT, 'actor'));
        $removed = $this->map($this->comment(DomainEvent::COMMENT_REMOVED, self::PARENT, 'actor'));
        $hidden = $this->map($this->comment(DomainEvent::COMMENT_HIDDEN, null, 'target'));
        $shown = $this->map($this->comment(DomainEvent::COMMENT_UNHIDDEN, null, 'target'));

        $this->assertSame([[ActionType::REPLY_CREATED, 'grant']], self::kinds($reply));
        $this->assertSame(
            [[ActionType::REPLY_CREATED, 'revoke'], [ActionType::USER_MENTIONED, 'revoke']],
            self::kinds($removed)
        );
        $this->assertSame($reply[0]->subjectKey, $removed[0]->subjectKey);
        $this->assertSame(
            [[ActionType::COMMENT_CREATED, 'revoke'], [ActionType::USER_MENTIONED, 'revoke']],
            self::kinds($hidden)
        );
        $this->assertSame(self::AUTHOR, $hidden[0]->profileId);
        $this->assertSame([[ActionType::COMMENT_CREATED, 'grant']], self::kinds($shown));
        $this->assertSame($hidden[0]->subjectKey, $shown[0]->subjectKey);
    }

    public function testACommentLikeGivesBothSidesAndItsRemovalRevokesBoth(): void
    {
        $added = $this->map($this->like(DomainEvent::LIKE_ADDED, 'comment', self::member(self::AUTHOR)));
        $removed = $this->map($this->like(DomainEvent::LIKE_REMOVED, 'comment', self::member(self::AUTHOR)));

        $this->assertSame(
            [[ActionType::LIKE_RECEIVED, 'grant'], [ActionType::LIKE_GIVEN, 'grant']],
            self::kinds($added)
        );
        $this->assertSame(self::AUTHOR, $added[0]->profileId);
        $this->assertSame(self::OTHER, $added[1]->profileId);
        $this->assertSame(QueuedEvent::subjectKey(ActionType::LIKE_RECEIVED, self::LIKE), $added[0]->subjectKey);
        $this->assertSame(self::COMMENT, $added[0]->referenceId);
        $this->assertSame(
            [[ActionType::LIKE_RECEIVED, 'revoke'], [ActionType::LIKE_GIVEN, 'revoke']],
            self::kinds($removed)
        );
        $this->assertSame($added[0]->subjectKey, $removed[0]->subjectKey);
        $this->assertSame($added[1]->subjectKey, $removed[1]->subjectKey);
    }

    public function testAPostLikeIsLikeGivenOnlyAndOnesOwnCommentEarnsNothing(): void
    {
        $post = $this->map($this->like(DomainEvent::LIKE_ADDED, 'post', null));
        $own = $this->map($this->like(DomainEvent::LIKE_ADDED, 'comment', self::member(self::OTHER)));

        $this->assertSame([[ActionType::LIKE_GIVEN, 'grant']], self::kinds($post));
        $this->assertSame(self::EVENT, $post[0]->id);
        $this->assertSame([], $own);
    }

    public function testSharesAndBookmarksHaveTheMemberAndPostAsSubject(): void
    {
        $types = [DomainEvent::POST_SHARED => 'POST_SHARED', DomainEvent::POST_BOOKMARKED => 'POST_BOOKMARKED'];
        foreach ($types as $type => $action) {
            $member = self::member(self::AUTHOR);
            $rows = $this->map(new DomainEvent(self::EVENT, $type, self::AT, $member, null, self::POST));

            $this->assertSame([[$action, 'grant']], self::kinds($rows));
            $this->assertSame(QueuedEvent::subjectKey($action, self::AUTHOR . ':' . self::POST), $rows[0]->subjectKey);
            $this->assertSame(self::POST, $rows[0]->referenceId);
        }
    }

    public function testBannedMembersAndMembersWithoutAnAccountEarnNothingButBannedOnesLose(): void
    {
        $banned = new EventMember(self::AUTHOR, true, 7);
        $guest = new EventMember(self::AUTHOR, false, null);

        foreach ([$banned, $guest] as $member) {
            $this->assertSame([], $this->map(new DomainEvent(
                self::EVENT,
                DomainEvent::COMMENT_CREATED,
                self::AT,
                $member,
                null,
                self::POST,
                'entity',
                self::COMMENT
            )));
        }
        $hidden = $this->map(new DomainEvent(
            self::EVENT,
            DomainEvent::COMMENT_HIDDEN,
            self::AT,
            null,
            $banned,
            self::POST,
            'entity',
            self::COMMENT
        ));
        $this->assertCount(2, $hidden);
        $this->assertSame([], $this->map(new DomainEvent(
            self::EVENT,
            DomainEvent::COMMENT_HIDDEN,
            self::AT,
            null,
            $guest,
            self::POST,
            'entity',
            self::COMMENT
        )));
    }

    public function testErasureAndAccountDeletionRecordNothing(): void
    {
        foreach ([DomainEvent::PROFILE_ERASED, DomainEvent::ACCOUNT_DELETED] as $type) {
            $event = new DomainEvent(self::EVENT, $type, self::AT, null, self::member(self::AUTHOR));
            $this->assertSame([], $this->map($event));
        }
        $this->assertNotContains(DomainEvent::PROFILE_ERASED, EventMapper::TYPES);
    }

    /**
     * @return list<QueuedEvent>
     */
    private function map(DomainEvent $event): array
    {
        return (new EventMapper())->map($event);
    }

    private function comment(string $type, ?string $parent, string $role): DomainEvent
    {
        $author = self::member(self::AUTHOR);

        return new DomainEvent(
            self::EVENT,
            $type,
            self::AT,
            'actor' === $role ? $author : null,
            'target' === $role ? $author : null,
            self::POST,
            'entity',
            self::COMMENT,
            $parent
        );
    }

    private function like(string $type, string $target, ?EventMember $author): DomainEvent
    {
        return new DomainEvent(
            self::EVENT,
            $type,
            self::AT,
            self::member(self::OTHER),
            $author,
            self::POST,
            'entity',
            'comment' === $target ? self::COMMENT : null,
            null,
            [],
            self::LIKE,
            $target,
            'comment' === $target ? self::COMMENT : self::POST
        );
    }

    private static function member(string $profileId): EventMember
    {
        return new EventMember($profileId, false, 7);
    }

    /**
     * @param list<QueuedEvent> $rows
     * @return list<array{string, string}>
     */
    private static function kinds(array $rows): array
    {
        return array_map(static fn (QueuedEvent $row): array => [$row->actionType, $row->kind], $rows);
    }
}
