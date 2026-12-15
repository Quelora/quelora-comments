<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

/**
 * OpenAI (`OpenAIModerationProvider`, specs/services.md §6.4): Chat Completions at api.openai.com.
 *
 * Differences from the original, for the models served today: the token limit is sent as `max_completion_tokens`
 * (`max_tokens` is deprecated and refused by reasoning models); `reasoning_effort` is `none` unless configured
 * (a configured `null` leaves it out, for a model without reasoning), so a one-word verdict spends no thinking
 * tokens; the answer is constrained to VerdictFormat's JSON schema (structured outputs, decision D24).
 */
final class OpenAiProvider extends ChatCompletionsProvider
{
    /** The endpoint. */
    public const ENDPOINT = 'https://api.openai.com/v1/chat/completions';

    /**
     * The default model: OpenAI's model for cost-sensitive, high-volume tasks when this provider was written
     * (December 2026; the original's `gpt-3.5-turbo` is shut down). Editable in the settings (`configJson.model`).
     */
    public const DEFAULT_MODEL = 'gpt-6-luna';

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'OpenAI';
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
        return 4096;
    }

    /**
     * {@inheritDoc}
     */
    protected function defaultTimeoutMs(): int
    {
        return 60000;
    }

    /**
     * {@inheritDoc}
     */
    protected function serviceFields(array $configJson, int $maxTokens): array
    {
        return ['max_completion_tokens' => LlmOptions::integer($configJson, 'max_completion_tokens', $maxTokens)]
            + self::configurable($configJson, 'reasoning_effort', 'none')
            + [
                'response_format' => [
                    'type' => 'json_schema',
                    'json_schema' => [
                        'name' => 'moderation_verdict',
                        'strict' => true,
                        'schema' => VerdictFormat::schema(),
                    ],
                ],
            ];
    }
}
