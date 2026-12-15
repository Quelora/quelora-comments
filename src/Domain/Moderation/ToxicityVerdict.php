<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation;

/**
 * A toxicity verdict: whether the text passes, and the scores the provider gave, which the comment stores (decision
 * D25). A text that was not scored (toxicity off, or the provider failed and the comment is accepted anyway) passes
 * without scores.
 *
 * @immutable
 */
final class ToxicityVerdict
{
    /**
     * @param bool                      $polite Whether the text passes every threshold.
     * @param array<string, float>|null $scores The six normalized scores, 0 to 1; null when the text was not scored.
     */
    public function __construct(public bool $polite, public ?array $scores = null)
    {
    }

    /**
     * A text that passes without having been scored.
     */
    public static function unscored(): self
    {
        return new self(true);
    }
}
