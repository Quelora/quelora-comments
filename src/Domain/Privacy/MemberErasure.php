<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Privacy;

use Quelora\Comments\Domain\Profiles\Social\SocialAccountStore;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\RowNotFound;

/**
 * Erases a member's personal data from the plugin's tables, a bounded batch per call, so that a large account is
 * erased over several pages of the WordPress eraser without a request running too long.
 *
 * Order: the content of the comments, then likes, bookmarks, shares, blocks, report entries and activities, then
 * the enabled extensions' data (ExtensionErasure), and the profile last, with the member's social accounts (decision
 * D145). Until that last step the profile keeps the account link and `author` that find it, so every page finds the
 * member again; once it is anonymized the member is no longer found and a new run has nothing to do.
 */
final class MemberErasure
{
    /**
     * Rows handled per call at most.
     */
    public const BATCH = 100;

    /** @var list<ErasureStep> */
    private array $steps;

    /**
     * @param CommentErasure    $comments   The content of comments and replies.
     * @param RelationErasure   $relations  Likes, bookmarks, shares, blocks, reports, activities.
     * @param ProfileAnonymizer $profile    The profile row.
     * @param int               $batch      Rows handled per call at most.
     * @param ErasureStep|null  $extensions The enabled extensions' data; null for none.
     * @param SocialAccountStore|null $social The member's social accounts; null leaves them.
     */
    public function __construct(
        CommentErasure $comments,
        RelationErasure $relations,
        private ProfileAnonymizer $profile,
        private int $batch = self::BATCH,
        ?ErasureStep $extensions = null,
        private ?SocialAccountStore $social = null
    ) {
        $this->steps = null === $extensions ? [$comments, $relations] : [$comments, $relations, $extensions];
    }

    /**
     * Runs the next batch of the member's erasure.
     *
     * @param int $userId The account the profile belongs to.
     * @throws DuplicateRow  When no free replacement handle was found.
     * @throws RowNotFound   When a comment disappeared meanwhile.
     * @throws DatabaseError
     */
    public function erase(ProfileRecord $profile, int $userId): ErasureResult
    {
        $left = max(1, $this->batch);
        $removed = false;
        foreach ($this->steps as $step) {
            $handled = $step->erase($profile, $left);
            $removed = $removed || $handled > 0;
            if ($handled >= $left) {
                return new ErasureResult($removed, false, false);
            }
            $left -= $handled;
        }
        $cleared = null !== $this->social && $this->social->clear($userId);
        $changed = $this->profile->anonymize($profile, $userId);

        return new ErasureResult(
            $removed || $changed || $cleared,
            ProfileAnonymizer::keepsLink($profile),
            true,
            $changed
        );
    }
}
