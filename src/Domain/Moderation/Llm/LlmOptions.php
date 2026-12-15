<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

use Quelora\Comments\Domain\Moderation\ModerationFailure;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are logged, never output.

/**
 * Reads the model parameters of a `configJson` object (specs/services.md §6.4) as the original providers did:
 * `parseInt(x || default, 10)` and `parseFloat(x || default)`, so a configured 0 falls back to the default.
 *
 * Sampling parameters (`temperature`, `topP`, `topK`) are sent only when configured: the original's defaults
 * (0.7, 0.9, 40) are refused or ignored by the reasoning models the providers serve today (decision D24).
 */
final class LlmOptions
{
    /** Longest wait for a provider, in seconds, whatever `timeout` says (specs/services.md §6.5). */
    public const MAX_TIMEOUT = 10.0;

    /** Shortest wait for a provider, in seconds. */
    public const MIN_TIMEOUT = 1.0;

    /**
     * Model names the providers accept: letters, digits and `._:-` (fine-tuned OpenAI models hold colons), at most
     * 100 characters. Anything else never reaches a URL or a request.
     */
    private const MODEL = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$/D';

    /** The number a string starts with, as `parseFloat` reads it. */
    private const LEADING_NUMBER = '/^\s*[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?/';

    /**
     * The configured `model`, or the provider's default when it is missing or empty (the original's
     * `configJson.model || default`).
     *
     * @param array<mixed> $configJson
     * @throws ModerationFailure When the configured name is not a model name.
     */
    public static function model(array $configJson, string $default, string $provider): string
    {
        $model = $configJson['model'] ?? null;
        if (null === $model || '' === $model || false === $model) {
            return $default;
        }
        if (!is_string($model) || 1 !== preg_match(self::MODEL, $model)) {
            throw new ModerationFailure($provider . ': the configured model is not a valid model name.');
        }

        return $model;
    }

    /**
     * Whether a model name is acceptable, for the settings rules.
     */
    public static function validModel(string $model): bool
    {
        return 1 === preg_match(self::MODEL, $model);
    }

    /**
     * `parseInt(configJson[key] || default, 10)`: a positive whole number, the default otherwise.
     *
     * @param array<mixed> $configJson
     */
    public static function integer(array $configJson, string $key, int $default): int
    {
        $number = self::number($configJson[$key] ?? null);

        return null === $number || (int) $number < 1 ? $default : (int) $number;
    }

    /**
     * A sampling parameter when configured as a number (or a string starting with one), else null: not sent.
     *
     * @param array<mixed> $configJson
     */
    public static function optional(array $configJson, string $key): int|float|null
    {
        $number = self::number($configJson[$key] ?? null);
        if (null === $number) {
            return null;
        }

        return floor($number) === $number && abs($number) < PHP_INT_MAX ? (int) $number : $number;
    }

    /**
     * Seconds to wait for the provider: `timeout` (milliseconds, `parseFloat(x || default)`) in seconds, at most
     * MAX_TIMEOUT and at least MIN_TIMEOUT (specs/services.md §6.5: a PHP request cannot wait a minute).
     *
     * @param array<mixed> $configJson
     * @param int          $defaultMs The original provider's default.
     */
    public static function timeout(array $configJson, int $defaultMs): float
    {
        $milliseconds = self::number($configJson['timeout'] ?? null);
        if (null === $milliseconds || $milliseconds <= 0.0) {
            $milliseconds = (float) $defaultMs;
        }

        return max(self::MIN_TIMEOUT, min(self::MAX_TIMEOUT, $milliseconds / 1000));
    }

    /**
     * A JSON value read by `parseFloat`: a number, or a string that starts with one; null otherwise.
     */
    private static function number(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            $number = (float) $value;
        } elseif (is_string($value) && 1 === preg_match(self::LEADING_NUMBER, $value, $match)) {
            $number = (float) $match[0];
        } else {
            return null;
        }

        return is_finite($number) ? $number : null;
    }
}
