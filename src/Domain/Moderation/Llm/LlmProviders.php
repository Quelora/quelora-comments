<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

use Quelora\Comments\Domain\Moderation\TokenUsage;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;

/**
 * The moderation service with every language model provider the plugin implements, as the comment pipeline and the
 * settings test use it.
 *
 * Each request waits at most `configJson.timeout` (capped at LlmOptions::MAX_TIMEOUT, retry included); the
 * settings screen proposes 5 s, so a comment that is also scored for toxicity (5 s) stays within the widget's 15 s
 * (decision D41).
 */
final class LlmProviders
{
    /**
     * The service with the OpenAI, Grok, DeepSeek and Gemini providers.
     *
     * @param RemoteHttp      $http  The transport.
     * @param TokenUsage|null $usage Where the tokens are counted.
     */
    public static function analysis(RemoteHttp $http, ?TokenUsage $usage): ModerationAnalysis
    {
        $transport = new LlmTransport(
            $http,
            static function (float $seconds): void {
                usleep((int) round($seconds * 1_000_000));
            },
            static fn (): float => microtime(true)
        );

        return new ModerationAnalysis(
            [
                'openai' => new OpenAiProvider($transport),
                'grok' => new GrokProvider($transport),
                'deepseek' => new DeepSeekProvider($transport),
                'gemini' => new GeminiProvider($transport),
            ],
            $usage
        );
    }
}
