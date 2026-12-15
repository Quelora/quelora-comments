<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site\Rules;

use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\JsValue;

/**
 * `Client.methods.validateEntityConfig`: placement rules apply only to non-deterministic placement.
 */
final class EntityConfigRules implements ModuleRules
{
    /**
     * {@inheritDoc}
     */
    public function check(array $module): void
    {
        $placement = $module['interactionPlacement'] ?? null;
        if (!JsValue::isObject($placement)) {
            throw InvalidSettings::because('interactionPlacement must be a non-null object');
        }
        $placement = (array) $placement;
        if (array_key_exists('deterministic', $placement) && !is_bool($placement['deterministic'])) {
            throw InvalidSettings::because('interactionPlacement.deterministic must be a boolean');
        }

        if (true !== ($placement['deterministic'] ?? null)) {
            self::checkSelectors($module, $placement);
        }

        if (array_key_exists('goTo', $module) && !is_bool($module['goTo'])) {
            throw InvalidSettings::because('goTo must be a boolean');
        }
        if (Limits::presentAndNotStringUpTo($module, 'hrefAttribute', 100)) {
            throw InvalidSettings::because('hrefAttribute must be a string with max length 100');
        }
    }

    /**
     * @param array<mixed> $module
     * @param array<mixed> $placement
     *
     * @throws InvalidSettings
     */
    private static function checkSelectors(array $module, array $placement): void
    {
        if (!self::isNonEmptyStringUpTo($module['selector'] ?? null, 100)) {
            throw InvalidSettings::because('selector must be a non-empty string with max length 100');
        }
        if (!self::isNonEmptyStringUpTo($module['entityIdAttribute'] ?? null, 100)) {
            throw InvalidSettings::because('entityIdAttribute must be a non-empty string with max length 100');
        }
        if (!in_array($placement['position'] ?? null, ['before', 'after', 'inside'], true)) {
            throw InvalidSettings::because(
                'interactionPlacement.position must be either "before", "after", or "inside"'
            );
        }
        if (Limits::presentAndNotStringUpTo($placement, 'relativeTo', 100)) {
            throw InvalidSettings::because('interactionPlacement.relativeTo must be a string with max length 100');
        }
    }

    /**
     * `value && typeof value === 'string' && value.length <= max`.
     */
    private static function isNonEmptyStringUpTo(mixed $value, int $max): bool
    {
        return is_string($value) && '' !== $value && JsValue::length($value) <= $max;
    }
}
