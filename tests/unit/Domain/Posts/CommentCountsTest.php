<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Posts;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Posts\CommentCount;
use Quelora\Comments\Domain\Posts\CommentCounts;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\RecordingCountSource;

/**
 * The request's comment counts (task 3.15): read in batches, each post once, from the source of the site's mode; a
 * database fault is "unknown".
 */
final class CommentCountsTest extends TestCase
{
    private RecordingCountSource $local;

    private RecordingCountSource $cloudSource;

    private bool $cloud = false;

    protected function setUp(): void
    {
        $this->local = new RecordingCountSource([
            4 => new CommentCount(3, 'aaaaaaaaaaaaaaaaaaaaaaaa'),
            5 => new CommentCount(0),
        ]);
        $this->cloudSource = new RecordingCountSource([4 => new CommentCount(9)]);
    }

    public function testTheDeferredPostsAreReadInOneBatchWithTheAskedOne(): void
    {
        $counts = $this->counts();
        $counts->defer(4);
        $counts->defer(5);
        $counts->defer(6);

        self::assertEquals(new CommentCount(0), $counts->find(5));
        self::assertEquals(new CommentCount(3, 'aaaaaaaaaaaaaaaaaaaaaaaa'), $counts->find(4));
        self::assertNull($counts->find(6), 'Absent from the source: unknown.');
        self::assertSame([[4, 5, 6]], $this->local->calls, 'One read for the three posts.');
    }

    public function testAPostIsReadOnceAndAnUndeferredOneAlone(): void
    {
        $counts = $this->counts();
        $counts->defer(4);
        $counts->find(4);
        $counts->defer(4);
        $counts->find(4);
        $counts->find(5);

        self::assertSame([[4], [5]], $this->local->calls);
    }

    public function testCloudModeReadsTheCloudSource(): void
    {
        $this->cloud = true;
        $counts = $this->counts();

        self::assertTrue($counts->fromCloud());
        self::assertEquals(new CommentCount(9), $counts->find(4), 'No admin app link in cloud mode.');
        self::assertSame([], $this->local->calls);
    }

    public function testADatabaseFaultIsUnknown(): void
    {
        $this->local->fail = true;

        self::assertNull($this->counts()->find(4));
    }

    public function testInvalidIdsReadNothing(): void
    {
        $counts = $this->counts();
        $counts->defer(0);
        $counts->defer(-3);

        self::assertNull($counts->find(0));
        self::assertSame([], $this->local->calls);
    }

    private function counts(): CommentCounts
    {
        return new CommentCounts(
            new EnabledPostTypes(new InMemoryOptionStore(), static fn (string $type): bool => true),
            $this->local,
            $this->cloudSource,
            fn (): bool => $this->cloud
        );
    }
}
