<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site\Rules;

use Quelora\Comments\Domain\Moderation\Llm\LlmOptions;
use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\JsValue;

/**
 * `Client.methods.validateModeration`, plus rules of the plugin's own: `failClosed` (decision D24) and
 * `threadModeration` (specs/frontend-moderation.md §3.2) are booleans, and a `configJson.model` is a model name, since
 * it becomes part of a provider's request (and of Gemini's URL).
 */
final class ModerationRules implements ModuleRules
{
    /**
     * {@inheritDoc}
     */
    public function check(array $module): void
    {
        if (Limits::longerThan($module['apiKey'] ?? null, 255)) {
            throw InvalidSettings::because('Moderation API key cannot exceed 255 characters');
        }
        if (JsValue::truthy($module['apiKeyCipher'] ?? null) && !is_string($module['apiKeyCipher'])) {
            throw InvalidSettings::because('apiKeyCipher must be a string');
        }
        if (Limits::longerThan($module['prompt'] ?? null, 5000)) {
            throw InvalidSettings::because('Moderation prompt cannot exceed 5000 characters');
        }
        Limits::checkConfigJson($module);
        if (array_key_exists('failClosed', $module) && !is_bool($module['failClosed'])) {
            throw InvalidSettings::because('Moderation failClosed must be a boolean');
        }
        if (array_key_exists('threadModeration', $module) && !is_bool($module['threadModeration'])) {
            throw InvalidSettings::because('Moderation threadModeration must be a boolean');
        }
        $model = is_array($module['configJson'] ?? null) ? ($module['configJson']['model'] ?? null) : null;
        if (null !== $model && '' !== $model && (!is_string($model) || !LlmOptions::validModel($model))) {
            throw InvalidSettings::because(
                'Moderation model must be a model name (letters, digits, ".", "_", ":", "-")'
            );
        }
    }
}
