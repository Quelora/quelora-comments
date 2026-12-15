<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Notifications\Email;

/**
 * The colors of the notification template (specs/services.md §15.6, §15.8): the original's, by name, and the
 * rule every other value must pass before it reaches the template's CSS.
 *
 * A color is a hexadecimal CSS color, `#rgb` or `#rrggbb`: nothing else can close the style sheet or add a
 * declaration, so a value from the settings or from the `quelora_comments_email_colors` filter is safe to insert as
 * written. Changes name the colors they replace; an unknown name or a value that is not a color is left out and the
 * color keeps its value.
 */
final class EmailColors
{
    /**
     * The original template's colors (`notificationTemplate.js`), as the plugin sends them without branding.
     *
     * @var array<string, string>
     */
    public const DEFAULTS = [
        'primary' => '#1fa8f5',
        'text' => '#333333',
        'background' => '#F4F6F8',
        'container' => '#FFFFFF',
        'secondaryText' => '#8899A6',
        'border' => '#EEEEEE',
    ];

    private const HEX = '/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/D';

    /**
     * Whether the value is a hexadecimal color, `#rgb` or `#rrggbb`.
     */
    public static function isHex(mixed $value): bool
    {
        return is_string($value) && 1 === preg_match(self::HEX, $value);
    }

    /**
     * The colors with the valid changes applied: only names the colors already have, only hexadecimal values. A
     * change that is not an array changes nothing.
     *
     * @param array<string, string> $colors  The current colors.
     * @param mixed                 $changes Colors by name.
     * @return array<string, string>
     */
    public static function merge(array $colors, mixed $changes): array
    {
        if (!is_array($changes)) {
            return $colors;
        }
        foreach ($colors as $name => $current) {
            $value = $changes[$name] ?? null;
            $colors[$name] = self::isHex($value) ? (string) $value : $current;
        }

        return $colors;
    }
}
