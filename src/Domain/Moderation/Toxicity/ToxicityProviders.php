<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Toxicity;

use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;

/**
 * The toxicity service with every provider the plugin implements, as the comment pipeline and the settings test
 * use it, and the providers' timeout.
 *
 * The original set no timeout. A comment waits for the provider, and the widget gives up on a comment after 15 s
 * (decision D41) with LLM moderation still to come, so the default is 5 s (specs/services.md §5.7), adjustable with
 * the `quelora_comments_toxicity_timeout` filter between MIN_TIMEOUT and MAX_TIMEOUT.
 */
final class ToxicityProviders
{
    /** The filter that adjusts the timeout, in seconds. */
    public const TIMEOUT_FILTER = 'quelora_comments_toxicity_timeout';

    /** Seconds a provider has to answer by default. */
    public const DEFAULT_TIMEOUT = 5.0;

    /** Shortest timeout the filter may set. */
    public const MIN_TIMEOUT = 1.0;

    /** Longest timeout the filter may set: well under the widget's 15 s. */
    public const MAX_TIMEOUT = 10.0;

    /**
     * The service with the Perspective and Detoxifi providers.
     *
     * @param RemoteHttp $http    The transport.
     * @param mixed      $timeout Seconds, as the filter returned them: a number is kept within the bounds, anything
     *                            else is the default.
     */
    public static function analysis(RemoteHttp $http, mixed $timeout): ToxicityAnalysis
    {
        $seconds = self::timeout($timeout);

        return new ToxicityAnalysis([
            'perspective' => new PerspectiveProvider($http, $seconds),
            'detoxifi' => new DetoxifiProvider($http, $seconds),
        ]);
    }

    /**
     * A filtered timeout within the bounds; the default when it is not a number.
     */
    public static function timeout(mixed $value): float
    {
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            return self::DEFAULT_TIMEOUT;
        }

        $seconds = (float) $value;

        return is_nan($seconds) ? self::DEFAULT_TIMEOUT : max(self::MIN_TIMEOUT, min(self::MAX_TIMEOUT, $seconds));
    }
}
