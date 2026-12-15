<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site\Rules;

use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\Site\ThreadSettings;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the API layer escapes these messages.

/**
 * The plugin's `thread` module (decision D146): only `display`, `drawer` or `inline_desktop`, and `inlineMaxHeight`,
 * the comments box's maximum height in CSS pixels, an integer from 360 to 1200. Both keys are optional; a missing one
 * takes its default when the settings are read.
 */
final class ThreadRules implements ModuleRules
{
    /**
     * @param array<mixed> $module
     *
     * @throws InvalidSettings
     */
    public function check(array $module): void
    {
        $invalid = array_values(array_diff(array_map('strval', array_keys($module)), ['display', 'inlineMaxHeight']));
        if ([] !== $invalid) {
            throw InvalidSettings::because('Invalid thread keys: ' . implode(', ', $invalid));
        }
        if (
            array_key_exists('display', $module)
            && !in_array($module['display'], ThreadSettings::DISPLAYS, true)
        ) {
            throw InvalidSettings::because(
                "'display' field in thread must be one of: " . implode(', ', ThreadSettings::DISPLAYS)
            );
        }
        if (
            array_key_exists('inlineMaxHeight', $module)
            && !ThreadSettings::acceptsInlineMaxHeight($module['inlineMaxHeight'])
        ) {
            throw InvalidSettings::because(sprintf(
                "'inlineMaxHeight' field in thread must be an integer from %d to %d",
                ThreadSettings::MIN_INLINE_MAX_HEIGHT,
                ThreadSettings::MAX_INLINE_MAX_HEIGHT
            ));
        }
    }
}
