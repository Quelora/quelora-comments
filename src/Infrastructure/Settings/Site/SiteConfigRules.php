<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site;

use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\JsValue;
use Quelora\Comments\Infrastructure\Settings\Site\Rules\AuthWidgetRules;
use Quelora\Comments\Infrastructure\Settings\Site\Rules\CaptchaRules;
use Quelora\Comments\Infrastructure\Settings\Site\Rules\EntityConfigRules;
use Quelora\Comments\Infrastructure\Settings\Site\Rules\GiphyRules;
use Quelora\Comments\Infrastructure\Settings\Site\Rules\ModerationRules;
use Quelora\Comments\Infrastructure\Settings\Site\Rules\ModuleRules;
use Quelora\Comments\Infrastructure\Settings\Site\Rules\RichContentRules;
use Quelora\Comments\Infrastructure\Settings\Site\Rules\ProfilesRules;
use Quelora\Comments\Infrastructure\Settings\Site\Rules\ThreadRules;
use Quelora\Comments\Infrastructure\Settings\Site\Rules\ToxicityRules;
use Quelora\Comments\Infrastructure\Settings\Site\Rules\TranslationRules;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the API layer escapes these messages.

/**
 * The validator of the site configuration tree: the original `Client.path('config').validate` and
 * `Client.methods.validateModule` (specs/admin-api.md §4.2), with their messages, stopping at the first error.
 *
 * The discarded modules (`login`, `cors`, `geolocation`) get only the checks every module gets (an object, a
 * boolean `enabled`): their own rules would reject a request over values that are thrown away anyway.
 */
final class SiteConfigRules
{
    /**
     * The tree the validator sees: the original removes the legacy keys silently before validating.
     *
     * @param array<mixed> $config Decoded JSON object.
     *
     * @return array<mixed>
     */
    public static function withoutLegacyKeys(array $config): array
    {
        foreach (SiteDefaults::LEGACY_KEYS as $key) {
            unset($config[$key]);
        }

        return $config;
    }

    /**
     * @param array<mixed> $config Decoded JSON object, legacy keys already removed.
     *
     * @throws InvalidSettings With the original message.
     */
    public static function check(array $config): void
    {
        $keys = array_map('strval', array_keys($config));
        $invalid = array_values(array_diff($keys, SiteDefaults::ALLOWED_MODULES));
        if ([] !== $invalid) {
            throw InvalidSettings::because('Invalid config keys: ' . implode(', ', $invalid));
        }

        foreach ($config as $name => $module) {
            $name = (string) $name;
            if (!JsValue::isObject($module)) {
                throw InvalidSettings::because(sprintf("Configuration for '%s' must be an object", $name));
            }
            $module = (array) $module;
            if (array_key_exists('enabled', $module) && !is_bool($module['enabled'])) {
                throw InvalidSettings::because(sprintf("'enabled' field in %s must be boolean", $name));
            }
            self::rulesFor($name)?->check($module);
        }
    }

    /**
     * The specific rules of a module; null for `language` (the original has none) and the discarded modules.
     */
    private static function rulesFor(string $module): ?ModuleRules
    {
        switch ($module) {
            case 'moderation':
                return new ModerationRules();
            case 'toxicity':
                return new ToxicityRules();
            case 'translation':
                return new TranslationRules();
            case 'entityConfig':
                return new EntityConfigRules();
            case 'captcha':
                return new CaptchaRules();
            case 'authWidget':
                return new AuthWidgetRules();
            case 'giphy':
                return new GiphyRules();
            case 'richContent':
                return new RichContentRules();
            case 'thread':
                return new ThreadRules();
            case 'profiles':
                return new ProfilesRules();
        }

        return null;
    }
}
