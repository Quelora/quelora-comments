<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Seo;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Seo\CloudCommentCounts;
use Quelora\Comments\Cloud\Seo\CloudThreadSnapshots;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryTransients;

/**
 * The counts of cloud mode (task 3.15, decision D139): the totals of the thread snapshots, read together, never the
 * cloud; a post without a snapshot, or with one taken for another `cid`, is unknown.
 */
final class CloudCommentCountsTest extends TestCase
{
    public function testTheSnapshotsGiveTheCountsAndArePrimedTogether(): void
    {
        $options = new InMemoryOptionStore();
        $transients = new InMemoryTransients();
        $snapshots = new CloudThreadSnapshots($transients, $options);
        $clientId = new ClientId($options);
        $snapshots->save(7, $clientId->current(), 12, [], 1_000);
        $snapshots->save(8, 'another-cid', 5, [], 1_000);
        $snapshots->save(9, $clientId->current(), 0, [], 1_000);

        $counts = (new CloudCommentCounts($snapshots, $clientId))->counts([7, 8, 9, 10]);

        self::assertSame([7, 9], array_keys($counts));
        self::assertSame(12, $counts[7]->count);
        self::assertNull($counts[7]->postId, 'Cloud posts are not opened in the admin app.');
        self::assertSame(0, $counts[9]->count);
        self::assertCount(1, $transients->primed, 'One priming for the four posts.');
        self::assertCount(4, $transients->primed[0]);
    }

    public function testNothingIsReadBeforeTheFirstSnapshot(): void
    {
        $options = new InMemoryOptionStore();
        $transients = new InMemoryTransients();

        $counts = (new CloudCommentCounts(new CloudThreadSnapshots($transients, $options), new ClientId($options)))
            ->counts([7]);

        self::assertSame([], $counts);
        self::assertSame([], $transients->primed);
    }
}
