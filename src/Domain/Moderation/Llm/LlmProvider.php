<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

use Quelora\Comments\Domain\Moderation\ModerationFailure;

/**
 * The language model service ModerationAnalysis asks: AiClientProvider, which goes through WordPress's AI Client.
 *
 * A provider sends the site's prompt as the user message and VerdictFormat's instruction as the system message, and
 * asks for a structured answer (decision D24). It does not read the verdict: ModerationAnalysis does.
 */
interface LlmProvider
{
    /**
     * The provider's name in failure messages, and in the token usage when a reply names no provider.
     */
    public function name(): string;

    /**
     * Whether a request with these parameters can be answered: AiClient::READY, or why not (AiClient's states).
     *
     * @param array<mixed> $configJson Model parameters (`model`, `max_tokens`, `timeout`).
     * @param string       $prompt     The prompt.
     * @throws ModerationFailure When a parameter is unusable: an invalid model name.
     */
    public function state(array $configJson, string $prompt): string;

    /**
     * The model's reply to one prompt.
     *
     * @param array<mixed> $configJson Model parameters (`model`, `max_tokens`, `timeout`).
     * @param string       $prompt     The prompt, the comment already in place of `{text}`.
     * @throws AiUnavailable     When nothing can answer; nothing was sent.
     * @throws ModerationFailure When the provider gives no answer: an invalid model name, a timeout, an HTTP error.
     *                           The message never holds the prompt.
     */
    public function complete(array $configJson, string $prompt): LlmReply;
}
