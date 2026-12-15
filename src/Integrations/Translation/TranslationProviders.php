<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Translation;

use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;
use Quelora\Comments\Infrastructure\Settings\Site\TranslationSettings;

/**
 * The translation and language detection providers the plugin implements (decision D83), by the name the settings
 * store, and their timeouts.
 *
 * A reader waits for a translation, so it has 5 s (specs/services.md §22); a comment waits for its language after the
 * other checks, so detection has 3 s (§7). Both are adjustable with a filter between MIN_TIMEOUT and MAX_TIMEOUT.
 * Every provider reports its calls and the characters they send (MeteredTranslator, MeteredDetector; stage 10).
 */
final class TranslationProviders
{
    /** The filter that adjusts the translation timeout, in seconds. */
    public const TRANSLATION_TIMEOUT_FILTER = 'quelora_comments_translation_timeout';

    /** The filter that adjusts the language detection timeout, in seconds. */
    public const DETECTION_TIMEOUT_FILTER = 'quelora_comments_language_detection_timeout';

    /** Seconds a translation provider has to answer by default. */
    public const TRANSLATION_TIMEOUT = 5.0;

    /** Seconds a detection provider has to answer by default. */
    public const DETECTION_TIMEOUT = 3.0;

    /** Shortest timeout a filter may set. */
    public const MIN_TIMEOUT = 1.0;

    /** Longest timeout a filter may set: under the widget's 15 s for a new comment (decision D41). */
    public const MAX_TIMEOUT = 10.0;

    /** Names of the translation providers. */
    public const TRANSLATORS = [GoogleTranslate::NAME];

    /** Names of the language detection providers. */
    public const DETECTORS = [DetectLanguage::NAME, GoogleTranslate::NAME];

    /**
     * The translation providers by name.
     *
     * @param mixed $timeout Seconds, as the filter returned them.
     * @return array<string, TextTranslator>
     */
    public static function translators(RemoteHttp $http, mixed $timeout): array
    {
        $seconds = self::timeout($timeout, self::TRANSLATION_TIMEOUT);

        return [GoogleTranslate::NAME => new MeteredTranslator(new GoogleTranslate($http, $seconds))];
    }

    /**
     * The language detection providers by name.
     *
     * @param mixed $timeout Seconds, as the filter returned them.
     * @return array<string, LanguageDetectionProvider>
     */
    public static function detectors(RemoteHttp $http, mixed $timeout): array
    {
        $seconds = self::timeout($timeout, self::DETECTION_TIMEOUT);

        return [
            DetectLanguage::NAME => new MeteredDetector(new DetectLanguage($http, $seconds)),
            GoogleTranslate::NAME => new MeteredDetector(new GoogleTranslate($http, $seconds)),
        ];
    }

    /**
     * Whether readers can have comments translated: translation is switched on, with a provider the plugin implements
     * and a key that can be decrypted. The key itself is not returned.
     */
    public static function translationReady(TranslationSettings $settings): bool
    {
        if (!$settings->enabled() || !in_array($settings->provider(), self::TRANSLATORS, true)) {
            return false;
        }
        try {
            return $settings->apiKey()->hasValue();
        } catch (UndecryptableSecret) {
            return false;
        }
    }

    /**
     * A filtered timeout within the bounds; the default when it is not a number.
     */
    public static function timeout(mixed $value, float $default): float
    {
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            return $default;
        }
        $seconds = (float) $value;

        return is_nan($seconds) ? $default : max(self::MIN_TIMEOUT, min(self::MAX_TIMEOUT, $seconds));
    }
}
