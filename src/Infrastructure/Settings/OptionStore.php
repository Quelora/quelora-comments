<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings;

/**
 * Key-value storage for the plugin's options.
 *
 * Abstracts the WordPress options API so that services can be unit-tested without WordPress.
 */
interface OptionStore
{
    /**
     * Returns the stored value, or $default when the option does not exist.
     *
     * @param mixed $default Value returned when the option is missing.
     */
    public function get(string $name, mixed $default = null): mixed;

    /**
     * Returns whether the option exists, whatever its value.
     */
    public function has(string $name): bool;

    /**
     * Creates or replaces the option.
     *
     * @param mixed $value    Any value the options API can store.
     * @param bool  $autoload Whether WordPress loads it on every request.
     */
    public function set(string $name, mixed $value, bool $autoload): void;

    /**
     * Deletes the option. Deleting a missing option is not an error.
     */
    public function delete(string $name): void;

    /**
     * Drops any copy of the option cached by this process, so the next get() or has() reads the database.
     *
     * Needed where another process may have changed the option since this request started, such as the schema
     * version read under the migration lock.
     */
    public function forget(string $name): void;
}
