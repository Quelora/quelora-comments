<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site\Rules;

use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\JsValue;

/**
 * `Client.methods.validateTranslation`.
 */
final class TranslationRules implements ModuleRules
{
    /**
     * {@inheritDoc}
     */
    public function check(array $module): void
    {
        if (Limits::longerThan($module['apiKey'] ?? null, 255)) {
            throw InvalidSettings::because('Translation API key cannot exceed 255 characters');
        }
        if (JsValue::truthy($module['apiKeyCipher'] ?? null) && !is_string($module['apiKeyCipher'])) {
            throw InvalidSettings::because('apiKeyCipher must be a string');
        }
        Limits::checkConfigJson($module);
    }
}
