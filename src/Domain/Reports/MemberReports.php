<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Reports;

use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Blocks\BlockRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportSubmission;
use Quelora\Comments\Infrastructure\Database\Transaction;

/**
 * Reports a member and, when asked, blocks them (`reportMember`, specs/services.md §9.2): the comment report's
 * algorithm with the profile as target and no context. One report per member, one entry per reporter; a repeat
 * report changes nothing and a resolved report is not reopened. Moderators resolve reports in wp-admin.
 */
final class MemberReports
{
    /**
     * @param ReportRepository $reports     Reports and their entries.
     * @param BlockRepository  $blocks      Blocks between profiles.
     * @param Transaction      $transaction The entry and the block together.
     * @param CacheService     $cache       Versions to bump.
     */
    public function __construct(
        private ReportRepository $reports,
        private BlockRepository $blocks,
        private Transaction $transaction,
        private CacheService $cache
    ) {
    }

    /**
     * Adds the reporter's entry (validated by the caller) and, with `blockUser`, blocks the member.
     *
     * @return bool Whether this call created a block (false when it existed already).
     * @throws DatabaseError
     */
    public function report(ProfileRecord $reporter, ProfileRecord $reported, ReportForm $form): bool
    {
        $submission = new ReportSubmission(
            $reported->id,
            'profile',
            $reported->id,
            null,
            $reporter->id,
            $form->type,
            $form->observation,
            $form->source
        );
        try {
            $blocked = $this->transaction->run(function () use ($submission, $reporter, $reported, $form): bool {
                $this->reports->submit($submission);

                return $form->block && $this->blocks->block($reporter->id, $reported->id, $reported->author);
            });
        } catch (DuplicateRow) {
            // A concurrent request of the same reporter (a retried submit) stored the same entry or block first.
            $blocked = false;
        }
        if ($blocked) {
            $this->cache->bump(CacheService::profile($reporter->id));
            $this->cache->bump(CacheService::profile($reported->id));
        }

        return $blocked;
    }
}
