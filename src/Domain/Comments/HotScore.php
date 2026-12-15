<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Comments;

/**
 * `calculateHotScore` at a comment's creation (specs/services.md §11.1, specs/data-model.md §5.4): no likes, no
 * replies and no age, so only the baseline and the author's trust count. Later scores are computed at query time
 * (decision D26, ThreadQuery).
 *
 * Decision D90 adds a baseline of 1 to the original's signal: `(1 + likes * 1.5 + replies * 2 + log10(trust + 1))
 * / (hours + 2)^1.8`. Without it a comment with no likes, replies or trust scored 0 forever, so such comments tied
 * and fell back to `_id`, below any older comment with one reply. With it every comment decays with age: without
 * engagement the order is newest first, and engagement lifts a comment for a limited time.
 */
final class HotScore
{
    /**
     * Gravity exponent of the formula: age in hours plus two, to this power, divides the signal.
     */
    private const GRAVITY = 1.8;

    /**
     * Signal every comment has before any engagement (decision D90).
     */
    private const BASELINE = 1.0;

    /**
     * The stored `ranking_score` of a new comment: `(1 + log10(max(trust, 0) + 1)) / 2^1.8`.
     *
     * @param float $trustScore The author's trust score snapshot.
     */
    public static function initial(float $trustScore): float
    {
        return (self::BASELINE + log10(max($trustScore, 0.0) + 1)) / pow(2, self::GRAVITY);
    }
}
