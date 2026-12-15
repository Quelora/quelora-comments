<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Profiles;

use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Text\JsString;

/**
 * One settings change, resolved exactly as the original `Profile.updateSettings` static resolves it
 * (specs/data-model.md §4.4): key normalization, aliases, the list of valid keys, boolean coercion and string
 * conversion. Error messages are the original's, because the API returns them.
 *
 * @immutable
 */
final class SettingsChange
{
    /**
     * Aliases accepted by the original, after the `settings.` prefix is removed.
     */
    private const ALIASES = [
        'privacy.activityVisibility' => 'privacy.showActivity',
        'activityVisibility' => 'privacy.showActivity',
        'followerApproval' => 'privacy.followerApproval',
        'notifications.types.replies' => 'notifications.comments',
        'notifications.types.likes' => 'notifications.postLikes',
        'notifications.types.newFollowers' => 'notifications.newFollowers',
        'notifications.types.newPosts' => 'notifications.newPost',
        'notifications.types.newPost' => 'notifications.newPost',
    ];

    /**
     * Valid keys and whether each holds a boolean (true) or a string (false).
     */
    private const KEYS = [
        'notifications.web' => true,
        'notifications.email' => true,
        'notifications.push' => true,
        'notifications.newFollowers' => true,
        'notifications.postLikes' => true,
        'notifications.comments' => true,
        'notifications.newPost' => true,
        'privacy.followerApproval' => true,
        'privacy.showActivity' => false,
        'interface.defaultLanguage' => false,
        'interface.defaultTheme' => false,
        'session.rememberSession' => true,
    ];

    /**
     * @param string      $path  Resolved key, for example `privacy.showActivity`.
     * @param bool|string $value Value to store.
     */
    private function __construct(public string $path, public bool|string $value)
    {
    }

    /**
     * Resolves a key and value as sent by the widget.
     *
     * @throws InvalidArgumentException With the original's message when the key or the value is invalid.
     */
    public static function resolve(string $key, mixed $value): self
    {
        $path = str_starts_with($key, 'settings.') ? substr($key, strlen('settings.')) : $key;
        $path = self::ALIASES[$path] ?? $path;

        if (!array_key_exists($path, self::KEYS)) {
            $message = sprintf('Invalid settings key: %s', $key);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the API layer.
            throw new InvalidArgumentException($message);
        }

        if (self::KEYS[$path]) {
            // JS: (val === false || val === 'false' || val === 0 || val === '0') ? false : true
            return new self($path, !(false === $value || 'false' === $value || 0 === $value || '0' === $value));
        }

        if ('privacy.showActivity' === $path && !in_array($value, ProfileSettings::SHOW_ACTIVITY, true)) {
            $message = sprintf(
                'Invalid showActivity value: %1$s. must be one of %2$s',
                self::jsString($value),
                implode(', ', ProfileSettings::SHOW_ACTIVITY)
            );
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the API layer.
            throw new InvalidArgumentException($message);
        }

        $string = self::jsString($value);
        if ('interface.defaultTheme' === $path && !in_array($string, ProfileSettings::THEMES, true)) {
            // Mongoose's enum validator (runValidators: true) rejects the update with this message (inferred).
            $message = sprintf(
                'Validation failed: settings.interface.defaultTheme: `%s` is not a valid enum value for path'
                . ' `settings.interface.defaultTheme`.',
                $string
            );
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped by the API layer.
            throw new InvalidArgumentException($message);
        }

        return new self($path, $string);
    }

    /**
     * Column that stores the resolved key: `settings_` followed by the path with dots turned into underscores.
     */
    public function column(): string
    {
        return 'settings_' . str_replace('.', '_', $this->path);
    }

    /**
     * Whether the change also sets `locale` (the original keeps both in step).
     */
    public function setsLocale(): bool
    {
        return 'interface.defaultLanguage' === $this->path;
    }

    /**
     * JavaScript's `String(value)` for the values a JSON body can carry.
     */
    public static function jsString(mixed $value): string
    {
        return JsString::of($value);
    }
}
