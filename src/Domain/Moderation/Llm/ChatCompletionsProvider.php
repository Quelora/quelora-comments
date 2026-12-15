<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

use Quelora\Comments\Domain\Moderation\ModerationFailure;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are logged, never output.

/**
 * A service with OpenAI's Chat Completions API (specs/services.md §6.4: OpenAI, Grok, DeepSeek):
 * `POST {endpoint}` with `Authorization: Bearer {apiKey}`, the instruction of VerdictFormat as the system message
 * and the prompt as the user message; the reply is `choices[0].message.content`, the usage
 * `usage.prompt_tokens`, `completion_tokens` and `total_tokens`.
 *
 * Each service says its endpoint, default model and the parameters that differ (the name of the token limit, the
 * structured output mode, how thinking is turned off).
 */
abstract class ChatCompletionsProvider implements LlmProvider
{
    /**
     * @param LlmTransport $transport The requests.
     */
    public function __construct(private LlmTransport $transport)
    {
    }

    /**
     * The endpoint.
     */
    abstract protected function endpoint(): string;

    /**
     * The model when the configuration names none.
     */
    abstract protected function defaultModel(): string;

    /**
     * The token limit when the configuration sets none (`max_tokens`).
     */
    abstract protected function defaultMaxTokens(): int;

    /**
     * The original SDK's timeout in milliseconds, used (capped) when the configuration sets none.
     */
    abstract protected function defaultTimeoutMs(): int;

    /**
     * The body's fields that differ between services: the token limit, the structured output mode, the reasoning
     * settings.
     *
     * @param array<mixed> $configJson
     * @param int          $maxTokens The token limit.
     * @return array<string, mixed>
     */
    abstract protected function serviceFields(array $configJson, int $maxTokens): array;

    /**
     * {@inheritDoc}
     */
    public function complete(string $apiKey, array $configJson, string $prompt): LlmReply
    {
        if ('' === $apiKey) {
            throw new ModerationFailure($this->name() . ': no API key is set.');
        }
        $model = LlmOptions::model($configJson, $this->defaultModel(), $this->name());
        $body = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => VerdictFormat::INSTRUCTION],
                ['role' => 'user', 'content' => $prompt],
            ],
        ];
        $temperature = LlmOptions::optional($configJson, 'temperature');
        if (null !== $temperature) {
            $body['temperature'] = $temperature;
        }
        $body += $this->serviceFields(
            $configJson,
            LlmOptions::integer($configJson, 'max_tokens', $this->defaultMaxTokens())
        );

        $answer = $this->transport->post(
            $this->name(),
            $this->endpoint(),
            ['Authorization' => 'Bearer ' . $apiKey],
            $body,
            LlmOptions::timeout($configJson, $this->defaultTimeoutMs()),
            $apiKey
        );

        return self::reply($answer, $model);
    }

    /**
     * A configured value that replaces a default; a configured `null` leaves the field out.
     *
     * @param array<mixed> $configJson
     * @return array<string, mixed>
     */
    protected static function configurable(array $configJson, string $key, mixed $default): array
    {
        if (!array_key_exists($key, $configJson)) {
            return null === $default ? [] : [$key => $default];
        }

        return null === $configJson[$key] ? [] : [$key => $configJson[$key]];
    }

    /**
     * Reads the reply and the usage of a Chat Completions answer.
     *
     * @param array<mixed> $answer
     */
    private static function reply(array $answer, string $model): LlmReply
    {
        $usage = is_array($answer['usage'] ?? null) ? $answer['usage'] : [];
        $prompt = AnswerValues::count($usage['prompt_tokens'] ?? null);
        $completion = AnswerValues::count($usage['completion_tokens'] ?? null);
        $total = AnswerValues::count($usage['total_tokens'] ?? null);
        $total = 0 === $total ? $prompt + $completion : $total;

        $choice = $answer['choices'][0] ?? null;
        $message = is_array($choice) && is_array($choice['message'] ?? null) ? $choice['message'] : null;
        $content = null === $message ? null : ($message['content'] ?? null);
        if (is_string($content) && '' !== trim($content)) {
            return new LlmReply($content, $model, $prompt, $completion, $total);
        }
        if (null !== $message && is_string($message['refusal'] ?? null) && '' !== $message['refusal']) {
            $problem = 'the model refused to answer';
        } elseif (null === $message) {
            $problem = 'the answer has no message';
        } else {
            $finish = $choice['finish_reason'] ?? null;
            $problem = 'the message is empty (finish reason ' . AnswerValues::word($finish) . ')';
        }

        return new LlmReply(null, $model, $prompt, $completion, $total, $problem);
    }
}
