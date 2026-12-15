<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Comments;

/**
 * Detects the language of a comment's text (specs/services.md §7, decision D83).
 */
interface LanguageDetector
{
    /**
     * The two-letter language of the text; `un` when the provider failed or found none (fail open); null when no
     * detection provider is set up, so the comment keeps the site's language.
     */
    public function detect(string $text): ?string;
}
