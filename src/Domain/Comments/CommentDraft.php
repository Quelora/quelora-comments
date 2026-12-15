<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Comments;

use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;

/**
 * A text the comment pipeline accepted, with what the write needs.
 *
 * @immutable
 */
final class CommentDraft
{
    /**
     * @param string                    $text           The cleaned text.
     * @param string                    $language       Two-letter language stored with the comment.
     * @param PostRecord                $post           The active post the comment belongs to.
     * @param array<string, float>|null $toxicityScores The six toxicity scores (decision D25); null when the text
     *                                                  was not scored.
     */
    public function __construct(
        public string $text,
        public string $language,
        public PostRecord $post,
        public ?array $toxicityScores = null
    ) {
    }

    /**
     * The `toxicity` score, kept in its own column (the original's `toxicityScoreAvg`, which read the wrong path and
     * was always 0, specs/services.md §5.6); null when the text was not scored.
     */
    public function toxicityScore(): ?float
    {
        return null === $this->toxicityScores ? null : ($this->toxicityScores['toxicity'] ?? 0.0);
    }
}
