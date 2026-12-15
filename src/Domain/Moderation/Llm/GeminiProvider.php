<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

use Quelora\Comments\Domain\Moderation\ModerationFailure;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are logged, never output.

/**
 * Google's Gemini (`GeminiModerationProvider`, specs/services.md §6.4): the REST form of the SDK's
 * `generateContent`, `POST …/v1beta/models/{model}:generateContent` with the key in `x-goog-api-key` (never in the
 * URL, so it cannot reach a log), VerdictFormat's instruction as `systemInstruction` and the answer constrained to
 * its schema (`responseMimeType` and `responseSchema`, decision D24).
 *
 * The reply is the concatenated text of the first candidate's parts, thought parts excluded (the SDK's
 * `response.text()`). The original counted prompt plus candidate tokens as the total; thinking tokens are billed
 * too, so they count as completion tokens and the total is `totalTokenCount` when the service gives it. A blocked
 * prompt or a candidate without text answers no text, which the caller treats as no verdict (the SDK threw).
 * `maxOutputTokens` is the configured one (default 1000); `temperature`, `topP` and `topK` are sent only when
 * configured, and `thinkingConfig` is passed through when configured as an object.
 */
final class GeminiProvider implements LlmProvider
{
    /** The endpoint, before the model name. */
    public const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/';

    /**
     * The default model: a stable, non-preview Flash-Lite model served by the API when this provider was written
     * (December 2026; the original's `gemini-1.5-pro` is shut down). Editable in the settings (`configJson.model`).
     */
    public const DEFAULT_MODEL = 'gemini-3.1-flash-lite';

    /** The original SDK set no timeout; the cap of LlmOptions applies. */
    private const DEFAULT_TIMEOUT_MS = 10000;

    /**
     * @param LlmTransport $transport The requests.
     */
    public function __construct(private LlmTransport $transport)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'Gemini';
    }

    /**
     * {@inheritDoc}
     */
    public function complete(string $apiKey, array $configJson, string $prompt): LlmReply
    {
        if ('' === $apiKey) {
            throw new ModerationFailure('Gemini: no API key is set.');
        }
        $model = LlmOptions::model($configJson, self::DEFAULT_MODEL, 'Gemini');
        $generation = ['maxOutputTokens' => LlmOptions::integer($configJson, 'maxOutputTokens', 1000)];
        foreach (['temperature', 'topP', 'topK'] as $parameter) {
            $value = LlmOptions::optional($configJson, $parameter);
            if (null !== $value) {
                $generation[$parameter] = $value;
            }
        }
        if (is_array($configJson['thinkingConfig'] ?? null)) {
            $generation['thinkingConfig'] = $configJson['thinkingConfig'];
        }
        $generation['responseMimeType'] = 'application/json';
        $generation['responseSchema'] = [
            'type' => 'OBJECT',
            'properties' => [
                'verdict' => ['type' => 'STRING', 'enum' => [VerdictFormat::APPROVED, VerdictFormat::REJECTED]],
                'reason' => ['type' => 'STRING'],
            ],
            'required' => ['verdict', 'reason'],
        ];
        $body = [
            'systemInstruction' => ['parts' => [['text' => VerdictFormat::INSTRUCTION]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
            'generationConfig' => $generation,
        ];

        $answer = $this->transport->post(
            'Gemini',
            self::ENDPOINT . rawurlencode($model) . ':generateContent',
            ['x-goog-api-key' => $apiKey],
            $body,
            LlmOptions::timeout($configJson, self::DEFAULT_TIMEOUT_MS),
            $apiKey
        );

        return self::reply($answer, $model);
    }

    /**
     * Reads the reply and the usage of a `generateContent` answer.
     *
     * @param array<mixed> $answer
     */
    private static function reply(array $answer, string $model): LlmReply
    {
        $usage = is_array($answer['usageMetadata'] ?? null) ? $answer['usageMetadata'] : [];
        $prompt = AnswerValues::count($usage['promptTokenCount'] ?? null);
        $completion = AnswerValues::count($usage['candidatesTokenCount'] ?? null)
            + AnswerValues::count($usage['thoughtsTokenCount'] ?? null);
        $total = AnswerValues::count($usage['totalTokenCount'] ?? null);
        $total = 0 === $total ? $prompt + $completion : $total;

        $candidate = $answer['candidates'][0] ?? null;
        if (!is_array($candidate)) {
            $blocked = $answer['promptFeedback']['blockReason'] ?? null;
            $problem = is_string($blocked)
                ? 'the prompt was blocked (' . AnswerValues::word($blocked) . ')'
                : 'the answer has no candidate';

            return new LlmReply(null, $model, $prompt, $completion, $total, $problem);
        }
        $text = '';
        $parts = $candidate['content']['parts'] ?? null;
        foreach (is_array($parts) ? $parts : [] as $part) {
            if (is_array($part) && is_string($part['text'] ?? null) && true !== ($part['thought'] ?? null)) {
                $text .= $part['text'];
            }
        }
        if ('' === trim($text)) {
            $finish = $candidate['finishReason'] ?? null;

            return new LlmReply(
                null,
                $model,
                $prompt,
                $completion,
                $total,
                'the candidate has no text (finish reason ' . AnswerValues::word($finish) . ')'
            );
        }

        return new LlmReply($text, $model, $prompt, $completion, $total);
    }
}
