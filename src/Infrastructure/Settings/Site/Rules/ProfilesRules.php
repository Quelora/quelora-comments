<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site\Rules;

use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\JsValue;
use Quelora\Comments\Infrastructure\Settings\Site\ProfilesSettings;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the API layer escapes these messages.

/**
 * The plugin's `profiles` module (decision D145, plan specs/social-accounts.md §3.1): only `socialLinks`, with
 * `enabled` and each network a boolean, `eligibility` one of everyone, level or comments, `minLevel` and
 * `minComments` integers within their bounds.
 */
final class ProfilesRules implements ModuleRules
{
    private const KEYS = ['enabled', 'networks', 'eligibility', 'minLevel', 'minComments'];

    /**
     * @param array<mixed> $module
     *
     * @throws InvalidSettings
     */
    public function check(array $module): void
    {
        self::onlyKeys($module, ['socialLinks'], 'profiles');
        if (!array_key_exists('socialLinks', $module)) {
            return;
        }
        if (!JsValue::isObject($module['socialLinks'])) {
            throw InvalidSettings::because("'socialLinks' field in profiles must be an object");
        }
        $links = (array) $module['socialLinks'];
        self::onlyKeys($links, self::KEYS, 'profiles.socialLinks');
        if (array_key_exists('enabled', $links) && !is_bool($links['enabled'])) {
            throw InvalidSettings::because("'enabled' field in profiles.socialLinks must be boolean");
        }
        if (array_key_exists('networks', $links)) {
            if (!JsValue::isObject($links['networks'])) {
                throw InvalidSettings::because("'networks' field in profiles.socialLinks must be an object");
            }
            $networks = (array) $links['networks'];
            self::onlyKeys($networks, ProfilesSettings::NETWORKS, 'profiles.socialLinks.networks');
            foreach ($networks as $network => $on) {
                if (!is_bool($on)) {
                    throw InvalidSettings::because(
                        sprintf("'%s' field in profiles.socialLinks.networks must be boolean", (string) $network)
                    );
                }
            }
        }
        if (
            array_key_exists('eligibility', $links)
            && !in_array($links['eligibility'], ProfilesSettings::ELIGIBILITIES, true)
        ) {
            throw InvalidSettings::because(
                "'eligibility' field in profiles.socialLinks must be one of: "
                . implode(', ', ProfilesSettings::ELIGIBILITIES)
            );
        }
        self::integer($links, 'minLevel', ProfilesSettings::MAX_LEVEL);
        self::integer($links, 'minComments', ProfilesSettings::MAX_COMMENTS);
    }

    /**
     * @param array<mixed> $object
     * @param list<string> $allowed
     *
     * @throws InvalidSettings
     */
    private static function onlyKeys(array $object, array $allowed, string $where): void
    {
        $invalid = array_values(array_diff(array_map('strval', array_keys($object)), $allowed));
        if ([] !== $invalid) {
            throw InvalidSettings::because(sprintf('Invalid %s keys: %s', $where, implode(', ', $invalid)));
        }
    }

    /**
     * @param array<mixed> $links
     *
     * @throws InvalidSettings
     */
    private static function integer(array $links, string $key, int $max): void
    {
        if (!array_key_exists($key, $links)) {
            return;
        }
        $value = $links[$key];
        if (!is_int($value) || $value < 0 || $value > $max) {
            throw InvalidSettings::because(
                sprintf("'%s' field in profiles.socialLinks must be an integer from 0 to %d", $key, $max)
            );
        }
    }
}
