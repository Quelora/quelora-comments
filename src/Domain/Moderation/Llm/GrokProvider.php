<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

/**
 * xAI's Grok (`GrokModerationProvider`, specs/services.md §6.4): Chat Completions at api.x.ai.
 *
 * The default model does not reason, so no reasoning setting is sent unless `reasoning_effort` is configured; the
 * answer is constrained to VerdictFormat's JSON schema (structured outputs, decision D24).
 */
final class GrokProvider extends ChatCompletionsProvider
{
    /** The endpoint. */
    public const ENDPOINT = 'https://api.x.ai/v1/chat/completions';

    /**
     * The default model: xAI's non-reasoning model when this provider was written (December 2026; the original's
     * `grok-3-beta` is no longer listed). Editable in the settings (`configJson.model`).
     */
    public const DEFAULT_MODEL = 'grok-4.20-0309-non-reasoning';

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'Grok';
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
            + self::configurable($configJson, 'reasoning_effort', null)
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
