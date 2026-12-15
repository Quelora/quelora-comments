<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

/**
 * DeepSeek (`DeepSeekModerationProvider`, specs/services.md §6.4): Chat Completions at api.deepseek.com.
 *
 * DeepSeek's models think unless told not to, so `thinking` is `{"type": "disabled"}` unless configured (a
 * configured `null` leaves it out); `reasoning_effort` is sent when configured. DeepSeek offers JSON mode but not
 * schemas: the answer is asked as a JSON object (`response_format: json_object`, decision D24) and the system
 * message describes it.
 */
final class DeepSeekProvider extends ChatCompletionsProvider
{
    /** The endpoint. */
    public const ENDPOINT = 'https://api.deepseek.com/chat/completions';

    /**
     * The default model: DeepSeek's general model when this provider was written (December 2026; the original's
     * `deepseek-chat` is no longer listed). Editable in the settings (`configJson.model`).
     */
    public const DEFAULT_MODEL = 'deepseek-flash';

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'DeepSeek';
    }

    /**
     * {@inheritDoc}
     */
    protected function endpoint(): string
    {
        return self::ENDPOINT;
    }

    /**
     * {@inheritDoc}
     */
    protected function defaultModel(): string
    {
        return self::DEFAULT_MODEL;
    }

    /**
     * {@inheritDoc}
     */
    protected function defaultMaxTokens(): int
    {
        return 1000;
    }

    /**
     * {@inheritDoc}
     */
    protected function defaultTimeoutMs(): int
    {
        return 30000;
    }

    /**
     * {@inheritDoc}
     */
    protected function serviceFields(array $configJson, int $maxTokens): array
    {
        return ['max_tokens' => $maxTokens]
            + self::configurable($configJson, 'thinking', ['type' => 'disabled'])
            + self::configurable($configJson, 'reasoning_effort', null)
            + ['response_format' => ['type' => 'json_object']];
    }
}
