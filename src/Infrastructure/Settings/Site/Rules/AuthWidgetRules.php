<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site\Rules;

use Quelora\Comments\Infrastructure\Settings\InvalidSettings;

/**
 * `Client.methods.validateAuthWidget`: selector and position are required only when the widget is enabled.
 */
final class AuthWidgetRules implements ModuleRules
{
    private const POSITIONS = ['before', 'after', 'inside'];

    /**
     * {@inheritDoc}
     */
    public function check(array $module): void
    {
        // `enabled` is a boolean or absent here: the generic module check ran first.
        if (true === ($module['enabled'] ?? null)) {
            $selector = $module['selector'] ?? null;
            if (!is_string($selector) || '' === $selector || Limits::longerThan($selector, 100)) {
                throw InvalidSettings::because(
                    'authWidget selector must be a non-empty string with max length 100 when enabled'
                );
            }
            if (!in_array($module['position'] ?? null, self::POSITIONS, true)) {
                throw InvalidSettings::because(
                    'authWidget position must be either "before", "after", or "inside" when enabled'
                );
            }
            return;
        }

        if (array_key_exists('selector', $module) && !is_string($module['selector'])) {
            throw InvalidSettings::because('authWidget selector must be a string');
        }
        if (array_key_exists('position', $module) && !in_array($module['position'], self::POSITIONS, true)) {
            throw InvalidSettings::because('authWidget position must be either "before", "after", or "inside"');
        }
    }
}
