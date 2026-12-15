<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site\Rules;

use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\JsValue;
use Quelora\Comments\Infrastructure\Settings\Site\RichContentSettings;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the API layer escapes these messages.

/**
 * The plugin's `richContent` module (decision D133, plan specs/rich-content.md §6.1): `embeds`, an object of the five
 * providers' booleans, and `codeHighlighting`, a boolean. Every key is optional; a missing one takes its default when
 * the settings are read.
 */
final class RichContentRules implements ModuleRules
{
    /**
     * {@inheritDoc}
     */
    public function check(array $module): void
    {
        $invalid = array_values(array_diff(array_map('strval', array_keys($module)), ['embeds', 'codeHighlighting']));
        if ([] !== $invalid) {
            throw InvalidSettings::because('Invalid richContent keys: ' . implode(', ', $invalid));
        }
        if (array_key_exists('embeds', $module)) {
            if (!JsValue::isObject($module['embeds'])) {
                throw InvalidSettings::because("Configuration for 'richContent.embeds' must be an object");
            }
            $embeds = (array) $module['embeds'];
            $unknown = array_values(array_diff(
                array_map('strval', array_keys($embeds)),
                RichContentSettings::PROVIDERS
            ));
            if ([] !== $unknown) {
                throw InvalidSettings::because('Invalid richContent.embeds keys: ' . implode(', ', $unknown));
            }
            foreach ($embeds as $provider => $on) {
                if (!is_bool($on)) {
                    throw InvalidSettings::because(
                        sprintf("'%s' field in richContent.embeds must be boolean", (string) $provider)
                    );
                }
            }
        }
        if (array_key_exists('codeHighlighting', $module) && !is_bool($module['codeHighlighting'])) {
            throw InvalidSettings::because("'codeHighlighting' field in richContent must be boolean");
        }
    }
}
