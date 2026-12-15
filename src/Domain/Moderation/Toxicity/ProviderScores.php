<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Toxicity;

/**
 * The normalized score object of specs/services.md §5.3, shared by the providers: the six metrics in their order,
 * each a number from 0 to 1, 0 when the provider gave none.
 */
final class ProviderScores
{
    /** The number a string starts with, as `parseFloat` reads it. */
    private const LEADING_NUMBER = '/^\s*[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?/';

    /**
     * The six metrics from a provider's values, read as JavaScript's `parseFloat(x) || 0.0` reads them: a number,
     * or a string that starts with one; anything else is 0. Values outside 0..1 are brought into it.
     *
     * @param array<string, mixed> $values Provider values by normalized metric name.
     * @return array<string, float> Each metric of ToxicityAnalysis::METRICS, in that order.
     */
    public static function normalize(array $values): array
    {
        $scores = [];
        foreach (ToxicityAnalysis::METRICS as $metric) {
            $scores[$metric] = self::ratio($values[$metric] ?? null);
        }

        return $scores;
    }

    /**
     * One value as a score.
     */
    private static function ratio(mixed $value): float
    {
        if (is_int($value) || is_float($value)) {
            $number = (float) $value;
        } elseif (is_string($value) && 1 === preg_match(self::LEADING_NUMBER, $value, $match)) {
            $number = (float) $match[0];
        } else {
            return 0.0;
        }
        if (is_nan($number)) {
            return 0.0;
        }

        return max(0.0, min(1.0, $number));
    }
}
