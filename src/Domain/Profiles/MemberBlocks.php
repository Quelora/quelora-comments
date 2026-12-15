<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles;

use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Blocks\BlockRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Transaction;

/**
 * A member blocking or unblocking another (`blockMember`, `unBlockMember`, specs/services.md §9.3). Blocks are
 * one-directional; the widget hides the blocked member's content. A block also ends every follow between the two,
 * both ways, and their pending follow requests (decision D89; the original removed only the blocker's follow of the
 * blocked member, without its counters), in the block's transaction; unblocking brings none of them back. Both
 * profiles' cache versions move, as the original invalidated both.
 */
final class MemberBlocks
{
    /**
     * @param BlockRepository  $blocks      Blocks between profiles; counters follow the rows (decision D6).
     * @param FollowRepository $follows     Follows and requests between profiles, with their counters.
     * @param Transaction      $transaction The block and the follows it ends, together.
     * @param CacheService     $cache       Versions to bump.
     */
    public function __construct(
        private BlockRepository $blocks,
        private FollowRepository $follows,
        private Transaction $transaction,
        private CacheService $cache
    ) {
    }

    /**
     * Blocks the member; false when the block already existed.
     *
     * @throws DatabaseError
     */
    public function block(ProfileRecord $blocker, ProfileRecord $blocked): bool
    {
        try {
            $created = $this->transaction->run(function () use ($blocker, $blocked): bool {
                if (!$this->blocks->block($blocker->id, $blocked->id, $blocked->author)) {
                    return false;
                }
                $this->follows->removeBetween($blocker->id, $blocked->id);

                return true;
            });
        } catch (DuplicateRow) {
            // A concurrent request (a double click) created the same block first.
            $created = false;
        }
        if ($created) {
            $this->invalidate($blocker, $blocked);
        }

        return $created;
    }

    /**
     * Removes the block; false when there was none.
     *
     * @throws DatabaseError
     */
    public function unblock(ProfileRecord $blocker, ProfileRecord $blocked): bool
    {
        $removed = $this->blocks->unblock($blocker->id, $blocked->id);
        if ($removed) {
            $this->invalidate($blocker, $blocked);
        }

        return $removed;
    }

    /**
     * Bumps both members' versions.
     */
    private function invalidate(ProfileRecord $blocker, ProfileRecord $blocked): void
    {
        $this->cache->bump(CacheService::profile($blocker->id));
        $this->cache->bump(CacheService::profile($blocked->id));
    }
}
