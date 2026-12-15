<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings;

/**
 * OptionStore backed by the WordPress options API of the current site.
 */
final class WordPressOptionStore implements OptionStore
{
    /**
     * Sentinel that cannot collide with a stored value, used to tell "missing" from "stored false".
     */
    private const MISSING = "\0quelora-comments-missing\0";

    /**
     * {@inheritDoc}
     */
    public function get(string $name, mixed $default = null): mixed
    {
        $value = get_option($name, self::MISSING);

        return self::MISSING === $value ? $default : $value;
    }

    /**
     * {@inheritDoc}
     */
    public function has(string $name): bool
    {
        return self::MISSING !== get_option($name, self::MISSING);
    }

    /**
     * {@inheritDoc}
     */
    public function set(string $name, mixed $value, bool $autoload): void
    {
        // update_option() only changes the autoload flag when the value changes; add_option() sets it on creation.
        if ($this->has($name)) {
            update_option($name, $value, $autoload);
            return;
        }
        add_option($name, $value, '', $autoload);
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $name): void
    {
        delete_option($name);
    }

    /**
     * {@inheritDoc}
     *
     * get_option() answers from the `alloptions` cache for autoloaded options, from the option's own cache entry
     * otherwise, and from `notoptions` for options it found missing; all three can predate a change made by another
     * process during this request.
     */
    public function forget(string $name): void
    {
        wp_cache_delete($name, 'options');
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
    }
}
