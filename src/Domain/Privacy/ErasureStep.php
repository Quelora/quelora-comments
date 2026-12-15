<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Privacy;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;

/**
 * One part of a member's personal-data erasure, done in bounded batches.
 */
interface ErasureStep
{
    /**
     * Erases at most `$limit` rows of the member and returns how many it handled. Fewer than `$limit` means the
     * step is finished; exactly `$limit` means rows may remain, and the next call goes on with them. Each call reads
     * what is left, so a step started again after a failure resumes without redoing anything.
     *
     * @throws DatabaseError
     */
    public function erase(ProfileRecord $profile, int $limit): int;
}
