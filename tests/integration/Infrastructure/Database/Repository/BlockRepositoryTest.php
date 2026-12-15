<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository;

use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Blocks\BlockRecord;

/**
 * Covers `quelora_profile_blocks`, `blockMember`, `unBlockMember` and `profiles.blockedCount` (§6.4, §12.1).
 */
final class BlockRepositoryTest extends RepositoryTestCase
{
    public function test_block_counts_on_the_blocker_once(): void
    {
        $alice = $this->makeProfile('alice');
        $bob = $this->makeProfile('bob');

        $this->assertTrue($this->blocks()->block($alice->id, $bob->id, $bob->author));
        $this->assertFalse($this->blocks()->block($alice->id, $bob->id, $bob->author), 'Already blocked.');

        $this->assertSame(1, $this->counter('quelora_profiles', 'blockedCount', $alice->id));
        $this->assertSame(0, $this->counter('quelora_profiles', 'blockedCount', $bob->id));
        $this->assertTrue($this->blocks()->isBlocked($alice->id, $bob->id));
        $this->assertFalse($this->blocks()->isBlocked($bob->id, $alice->id));
        $block = $this->blocks()->find($alice->id, $bob->id);
        $this->assertNotNull($block);
        $this->assertSame($bob->author, $block->blockedAuthor);
        $this->assertSame('other', $block->reason);
    }

    public function test_unblock_decrements_the_blocker(): void
    {
        $alice = $this->makeProfile('alice');
        $bob = $this->makeProfile('bob');
        $this->blocks()->block($alice->id, $bob->id, $bob->author);

        $this->assertTrue($this->blocks()->unblock($alice->id, $bob->id));
        $this->assertFalse($this->blocks()->unblock($alice->id, $bob->id), 'Nothing left to unblock.');

        // D6: the original never decrements blockedCount on unblock (§17-D4).
        $this->assertSame(0, $this->counter('quelora_profiles', 'blockedCount', $alice->id));
        $this->assertFalse($this->blocks()->isBlocked($alice->id, $bob->id));
    }

    public function test_a_block_is_unique_per_pair(): void
    {
        $alice = $this->makeProfile('alice');
        $bob = $this->makeProfile('bob');
        $this->blocks()->block($alice->id, $bob->id, $bob->author);

        try {
            $twin = new BlockRecord($this->ids->generate(), $alice->id, $bob->id, $bob->author, $this->now());
            $this->blocks()->insert($twin);
            $this->fail('Expected a duplicate.');
        } catch (DuplicateRow $duplicate) {
            $this->assertSame('blocker_blocked', $duplicate->key());
        }

        $this->assertSame(1, $this->counter('quelora_profiles', 'blockedCount', $alice->id));
    }

    public function test_pages_by_blocker_and_recount(): void
    {
        $alice = $this->makeProfile('alice');
        $others = [$this->makeProfile('bob'), $this->makeProfile('carol'), $this->makeProfile('dave')];
        foreach ($others as $other) {
            $this->clock->advance(1000);
            $this->blocks()->block($alice->id, $other->id, $other->author);
        }
        $this->blocks()->unblock($alice->id, $others[0]->id);

        $page = $this->blocks()->pageByBlocker($alice->id, null, 1);

        $this->assertSame([$others[2]->id], array_map(fn (BlockRecord $b): string => $b->blockedId, $page));
        $this->assertSame([$others[1]->id], array_map(
            fn (BlockRecord $b): string => $b->blockedId,
            $this->blocks()->pageByBlocker($alice->id, $page[0]->id, 10)
        ));
        $this->assertCountersMatchRecount([], [$alice->id, $others[1]->id], []);
    }
}
