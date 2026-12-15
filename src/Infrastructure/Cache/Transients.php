<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Cache;

/**
 * WordPress transients: values that expire, kept in the persistent object cache when the site has one and in the
 * options table otherwise. Only answers of remote services the spec says to cache use them (the Giphy proxy, specs/
 * services.md §13; the cloud's public threads in cloud mode, specs/cloud-mode.md §6.2); the plugin's own cache layer
 * and rate limits never do (decision D70).
 *
 * Names are at most 172 characters, WordPress's limit; values are never false, so null means "not cached".
 */
interface Transients
{
    /**
     * The stored value, or null when it is missing or expired.
     */
    public function get(string $name): mixed;

    /**
     * Loads many transients at once, so the get() calls that follow need no query of their own.
     *
     * @param list<string> $names
     */
    public function prime(array $names): void;

    /**
     * Stores a value for $ttl seconds, replacing any previous one.
     *
     * @param mixed $value Any value but false that WordPress can serialize.
     */
    public function set(string $name, mixed $value, int $ttl): void;
}
