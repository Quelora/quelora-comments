<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

/**
 * Values read from a provider's answer, shared by the providers.
 */
final class AnswerValues
{
    /**
     * A token count; 0 when absent or not a positive whole number.
     */
    public static function count(mixed $value): int
    {
        return is_int($value) && $value > 0 ? $value : 0;
    }

    /**
     * A service's enum value (a finish or block reason) as it may appear in a log line: letters, digits, `_` and
     * `-`, at most 40 characters; `unknown` when it is not a string.
     */
    public static function word(mixed $value): string
    {
        $word = is_string($value) ? substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', $value), 0, 40) : '';

        return '' === $word ? 'unknown' : $word;
    }
}
