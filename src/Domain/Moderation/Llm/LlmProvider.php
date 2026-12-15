<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

use Quelora\Comments\Domain\Moderation\ModerationFailure;

/**
 * One language model service, called by ModerationAnalysis: OpenAiProvider, GrokProvider, DeepSeekProvider and
 * GeminiProvider (specs/services.md §6.4), registered by LlmProviders.
 *
 * A provider sends the site's prompt as the user message and VerdictFormat's instruction as the system message, and
 * asks its service for a structured answer (decision D24). It does not read the verdict: ModerationAnalysis does.
 */
interface LlmProvider
{
    /**
     * The provider's name as the token usage records it (`OpenAI`, `Grok`, `DeepSeek`, `Gemini`, the original's
     * `providerName`).
     */
    public function name(): string;

    /**
     * The model's reply to one prompt.
     *
     * @param string       $apiKey     The provider's API key, plaintext.
     * @param array<mixed> $configJson Model parameters (`model`, `max_tokens`, `timeout`, …).
     * @param string       $prompt     The prompt, the comment already in place of `{text}`.
     * @throws ModerationFailure When the provider gives no answer: no key, an invalid model name, a timeout, an HTTP
     *                           error, a body that is not JSON. The message never holds the key or the prompt.
     */
    public function complete(string $apiKey, array $configJson, string $prompt): LlmReply;
}
