<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

use Quelora\Comments\Domain\Moderation\TokenUsage;

/**
 * The moderation service as the comment pipeline, the settings test and the status screens use it: one provider,
 * WordPress's AI Client.
 *
 * Each request waits at most `configJson.timeout` (capped at LlmOptions::MAX_TIMEOUT); the settings screen proposes
 * 5 s, so a comment that is also scored for toxicity (5 s) stays within the widget's 15 s (decision D41).
 */
final class LlmProviders
{
    /**
     * The service that asks WordPress's AI Client.
     *
     * @param AiClient        $client The AI Client.
     * @param TokenUsage|null $usage  Where the tokens are counted.
     */
    public static function analysis(AiClient $client, ?TokenUsage $usage): ModerationAnalysis
    {
        return new ModerationAnalysis(new AiClientProvider($client), $usage);
    }
}
