<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation;

/**
 * Scores the toxicity of a new comment or edit (`toxicityService.analyze`, specs/services.md §5). The comment
 * pipeline asks only when the post's `moderation.enable_toxicity_filter` is on; whether a provider is configured
 * is the implementation's business (SiteToxicityScorer).
 */
interface ToxicityScorer
{
    /**
     * The verdict on a cleaned text.
     *
     * @param string $text     The cleaned comment text.
     * @param string $language Two-letter language of the comment (the site's, decision D13), a hint for the provider.
     * @throws ModerationFailure When the configuration cannot score at all (a provider the plugin does not know); the
     *                           comment is then refused (`Error analyzing toxicity`). A provider that does not
     *                           answer is not such a case: the text passes unscored (fail open, §5.4).
     */
    public function score(string $text, string $language): ToxicityVerdict;
}
