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
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportSubmission;
use Quelora\Comments\Infrastructure\Database\Transaction;

/**
 * Reports a comment and, when asked, blocks its author (`reportComment`, specs/services.md §9.1; specs/data-model.md
 * §7.3). One report per comment, one entry per reporter: a repeat report changes nothing. Reporting hides nothing and
 * notifies nobody; moderators resolve reports in wp-admin.
 */
final class CommentReports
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
     * Adds the reporter's entry and, with `$block`, blocks the comment's author.
     *
     * @param string      $type        Entry `report_type` (validated by the caller).
     * @param string|null $observation Entry `reason`.
     * @param string|null $source      Entry `source`.
     * @return bool Whether the author was blocked by this call (false when the block existed, or for one's own
     *              comment: nobody blocks themselves, decision D31).
     * @throws DatabaseError
     */
    public function report(
        CommentRecord $comment,
        ProfileRecord $reporter,
        ProfileRecord $reported,
        string $type,
        ?string $observation,
        ?string $source,
        bool $block
    ): bool {
        $submission = new ReportSubmission(
            $comment->id,
            'comment',
            $reported->id,
            $comment->post,
            $reporter->id,
            $type,
            $observation,
            $source
        );
        try {
            $blocked = $this->transaction->run(function () use ($submission, $reporter, $reported, $block): bool {
                $this->reports->submit($submission);

                return $block && $reporter->id !== $reported->id
                    && $this->blocks->block($reporter->id, $reported->id, $reported->author);
            });
        } catch (DuplicateRow) {
            // A concurrent request of the same reporter (a retried submit) stored the same entry or block first.
            $blocked = false;
        }
        if ($blocked) {
            $this->cache->bump(CacheService::profile($reporter->id));
        }

        return $blocked;
    }
}
