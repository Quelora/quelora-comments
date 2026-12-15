<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Toxicity;

use Quelora\Comments\Domain\Moderation\ModerationFailure;

/**
 * One toxicity scoring service, called by ToxicityAnalysis: PerspectiveProvider and DetoxifiProvider
 * (specs/services.md §5.4, §5.5), registered by ToxicityProviders.
 */
interface ToxicityProvider
{
    /**
     * The provider's scores of a text, normalized to the six metrics of specs/services.md §5.3.
     *
     * @param string               $text        The text to score.
     * @param string               $language    Two-letter language of the text, a hint for the provider.
     * @param array<string, mixed> $credentials `apiKey`, `url`, `languages` and `doNotStore` of the provider
     *                                          (`providerDetails.<provider>` or the legacy flat fields), plaintext.
     * @return array<string, float> Each metric, 0 to 1, in the order of ToxicityAnalysis::METRICS.
     * @throws ModerationFailure When the provider gives no scores: no key, timeout, HTTP error, unreadable answer.
     */
    public function scores(string $text, string $language, array $credentials): array;
}
