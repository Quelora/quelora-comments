<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site\Rules;

use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\JsValue;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the API layer escapes these messages.

/**
 * `Client.methods.validateToxicity`: the legacy flat format (`apiKey`, `threshold`) and the per-provider format.
 */
final class ToxicityRules implements ModuleRules
{
    /**
     * Metrics a threshold may be set for.
     */
    public const METRICS = ['toxicity', 'severe_toxicity', 'obscene', 'threat', 'insult', 'identity_attack'];

    /**
     * {@inheritDoc}
     */
    public function check(array $module): void
    {
        if (Limits::longerThan($module['apiKey'] ?? null, 255)) {
            throw InvalidSettings::because('Toxicity API key cannot exceed 255 characters');
        }
        if (JsValue::truthy($module['apiKeyCipher'] ?? null) && !is_string($module['apiKeyCipher'])) {
            throw InvalidSettings::because('apiKeyCipher must be a string');
        }
        if (array_key_exists('threshold', $module) && !self::isRatio($module['threshold'])) {
            throw InvalidSettings::because('Toxicity threshold must be a number between 0 and 1.');
        }
        Limits::checkConfigJson($module);
        if (array_key_exists('thresholds', $module)) {
            self::checkThresholds($module['thresholds']);
        }
        if (JsValue::truthy($module['providerDetails'] ?? null)) {
            self::checkProviderDetails($module['providerDetails']);
        }
    }

    /**
     * @throws InvalidSettings
     */
    private static function checkThresholds(mixed $thresholds): void
    {
        if (!JsValue::isObject($thresholds)) {
            throw InvalidSettings::because('Toxicity thresholds must be a valid object.');
        }
        foreach ((array) $thresholds as $metric => $value) {
            $metric = (string) $metric;
            if (!in_array($metric, self::METRICS, true)) {
                throw InvalidSettings::because('Invalid toxicity threshold metric: ' . $metric);
            }
            if (!self::isRatio($value)) {
                throw InvalidSettings::because(
                    sprintf('Toxicity threshold for %s must be a number between 0 and 1.', $metric)
                );
            }
        }
    }

    /**
     * @throws InvalidSettings
     */
    private static function checkProviderDetails(mixed $providerDetails): void
    {
        if (!JsValue::isObject($providerDetails)) {
            throw InvalidSettings::because('providerDetails must be a valid object');
        }
        foreach ((array) $providerDetails as $provider => $details) {
            // The original reads `details.apiKey` without a type check; on a string or a number that is undefined.
            if (!is_array($details)) {
                continue;
            }
            if (Limits::longerThan($details['apiKey'] ?? null, 255)) {
                throw InvalidSettings::because(sprintf('apiKey for %s cannot exceed 255 characters', $provider));
            }
            if (JsValue::truthy($details['apiKeyCipher'] ?? null) && !is_string($details['apiKeyCipher'])) {
                throw InvalidSettings::because(sprintf('apiKeyCipher for %s must be a string', $provider));
            }
        }
    }

    private static function isRatio(mixed $value): bool
    {
        return JsValue::isNumber($value) && $value >= 0 && $value <= 1;
    }
}
