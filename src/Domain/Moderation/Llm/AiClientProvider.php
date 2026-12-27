<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

/**
 * The language model behind WordPress's AI Client: the only provider of the moderation.
 *
 * The site's prompt is the user message and VerdictFormat's instruction the system instruction; the answer is asked
 * as JSON with VerdictFormat's schema (decision D24). Of `configJson` it reads `max_tokens`, `timeout` (milliseconds,
 * at most LlmOptions::MAX_TIMEOUT) and `model`, a model name the AI Client prefers when the site has it. Which
 * provider and model answer is the site owner's choice in Settings → Connectors.
 */
final class AiClientProvider implements LlmProvider
{
    /** The name in failure messages, and in the token usage when a reply names no provider. */
    public const NAME = 'WordPress AI Client';

    /** Tokens of an answer unless `max_tokens` says otherwise: a verdict is one short JSON object. */
    public const DEFAULT_MAX_TOKENS = 1000;

    /** Milliseconds to wait unless `timeout` says otherwise, as the settings screen proposes (decision D41). */
    public const DEFAULT_TIMEOUT_MS = 5000;

    /**
     * @param AiClient $client WordPress's AI Client.
     */
    public function __construct(private AiClient $client)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return self::NAME;
    }

    /**
     * {@inheritDoc}
     */
    public function state(array $configJson, string $prompt): string
    {
        return $this->client->state(self::request($configJson, $prompt));
    }

    /**
     * {@inheritDoc}
     */
    public function complete(array $configJson, string $prompt): LlmReply
    {
        return $this->client->generate(self::request($configJson, $prompt));
    }

    /**
     * @param array<mixed> $configJson
     */
    private static function request(array $configJson, string $prompt): AiRequest
    {
        $model = LlmOptions::model($configJson, '', self::NAME);

        return new AiRequest(
            $prompt,
            VerdictFormat::INSTRUCTION,
            VerdictFormat::schema(),
            LlmOptions::integer($configJson, 'max_tokens', self::DEFAULT_MAX_TOKENS),
            LlmOptions::timeout($configJson, self::DEFAULT_TIMEOUT_MS),
            '' === $model ? [] : [$model]
        );
    }
}
