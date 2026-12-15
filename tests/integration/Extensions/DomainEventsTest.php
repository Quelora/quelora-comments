<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions;

use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\Events\DomainEvents;
use Quelora\Comments\Extensions\Events\EventMember;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;
use Quelora\Comments\Tests\Unit\Doubles\RecordingExtension;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Delivery of domain events against the real transaction (specs/gamification.md §11.1 item 2): after the outermost
 * commit, never for work that rolled back, at once outside a transaction, and not even built while nobody listens.
 */
final class DomainEventsTest extends WP_UnitTestCase
{
    /** @var list<string> */
    private array $log = [];

    private ExtensionPoints $points;

    private Transaction $transaction;

    public function set_up(): void
    {
        parent::set_up();
        $this->log = [];
        $this->points = new ExtensionPoints(function (string $line): void {
            $this->log[] = $line;
        });
        global $wpdb;
        // The test suite runs each test in a transaction it rolls back: never commit it.
        $this->transaction = new Transaction($wpdb, true);
    }

    public function test_nothing_is_built_while_nobody_listens(): void
    {
        $built = 0;

        $this->events()->raise(DomainEvent::POST_SHARED, static function () use (&$built): DomainEvent {
            ++$built;

            return new DomainEvent('x', DomainEvent::POST_SHARED, 'now');
        });

        $this->assertSame(0, $built);
    }

    public function test_an_event_raised_in_a_transaction_is_delivered_after_its_commit(): void
    {
        $recorder = RecordingExtension::into($this->points);
        $open = [];
        $recorder->onEvent = function () use (&$open): void {
            $open[] = $this->transaction->active();
        };

        $this->transaction->run(function () use ($recorder): void {
            $this->raise(DomainEvent::POST_SHARED);
            $this->assertSame([], $recorder->events);
        });

        $this->assertSame([DomainEvent::POST_SHARED], $recorder->types());
        $this->assertSame([false], $open);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{24}$/D', $recorder->events[0]->id);
        $this->assertSame('2026-12-09 10:00:00.000', $recorder->events[0]->occurredAt);
    }

    public function test_an_event_of_work_that_rolled_back_is_never_delivered(): void
    {
        $recorder = RecordingExtension::into($this->points);

        try {
            $this->transaction->run(function (): void {
                $this->raise(DomainEvent::LIKE_ADDED);
                throw new RuntimeException('the write failed');
            });
        } catch (RuntimeException) {
            // Expected.
        }
        $this->transaction->run(function (): void {
            $this->raise(DomainEvent::POST_SHARED);
        });

        $this->assertSame([DomainEvent::POST_SHARED], $recorder->types());
    }

    public function test_an_event_raised_outside_a_transaction_is_delivered_at_once(): void
    {
        $recorder = RecordingExtension::into($this->points);

        $this->raise(DomainEvent::POST_BOOKMARKED);

        $this->assertSame([DomainEvent::POST_BOOKMARKED], $recorder->types());
    }

    public function test_each_event_gets_its_own_id(): void
    {
        $recorder = RecordingExtension::into($this->points);

        $this->raise(DomainEvent::POST_SHARED);
        $this->raise(DomainEvent::POST_SHARED);

        $this->assertNotSame($recorder->events[0]->id, $recorder->events[1]->id);
    }

    public function test_an_event_that_cannot_be_built_is_logged_and_skipped(): void
    {
        $recorder = RecordingExtension::into($this->points);
        $events = new DomainEvents(
            $this->points,
            $this->transaction,
            ObjectIdGenerator::fromSystem(),
            new FixedClock(1796810400000),
            static fn (string $id): ?EventMember => throw new DatabaseError('gone')
        );

        $events->raise(
            DomainEvent::COMMENT_HIDDEN,
            static fn (string $id, string $at): DomainEvent => new DomainEvent(
                $id,
                DomainEvent::COMMENT_HIDDEN,
                $at,
                target: $events->member('a')
            )
        );

        $this->assertSame([], $recorder->events);
        $this->assertCount(1, $this->log);
        $this->assertStringContainsString('extension core, building a comment.hidden event failed', $this->log[0]);
    }

    private function raise(string $type): void
    {
        $this->events()->raise(
            $type,
            static fn (string $id, string $at): DomainEvent => new DomainEvent($id, $type, $at)
        );
    }

    private function events(): DomainEvents
    {
        return new DomainEvents(
            $this->points,
            $this->transaction,
            ObjectIdGenerator::fromSystem(),
            // 2026-12-09 10:00:00 UTC.
            new FixedClock(1796810400000),
            static fn (string $id): ?EventMember => null
        );
    }
}
