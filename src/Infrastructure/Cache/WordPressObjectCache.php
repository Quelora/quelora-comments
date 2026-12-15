<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Cache;

/**
 * The WordPress object cache (`wp_cache_*`) in the plugin's own group.
 *
 * The group is per site on a network (WordPress prefixes keys with the blog id), which matches the plugin's tables.
 */
final class WordPressObjectCache implements ObjectCache
{
    /**
     * Cache group of every key the plugin stores (docs/architecture.md, Caching).
     */
    public const GROUP = 'quelora';

    /**
     * {@inheritDoc}
     *
     * True only with an object-cache drop-in; the built-in cache forgets everything at the end of the request.
     */
    public function isPersistent(): bool
    {
        return (bool) wp_using_ext_object_cache();
    }

    /**
     * {@inheritDoc}
     */
    public function get(string $key): mixed
    {
        $found = false;
        $value = wp_cache_get($key, self::GROUP, false, $found);

        return $found ? $value : null;
    }

    /**
     * {@inheritDoc}
     */
    public function set(string $key, mixed $value, int $ttl): void
    {
        wp_cache_set($key, $value, self::GROUP, $ttl);
    }

    /**
     * {@inheritDoc}
     */
    public function add(string $key, mixed $value, int $ttl): bool
    {
        return wp_cache_add($key, $value, self::GROUP, $ttl);
    }

    /**
     * {@inheritDoc}
     */
    public function increment(string $key, int $ttl): int
    {
        // wp_cache_incr() does not create a missing key, so create it first; add() is a no-op when it exists.
        wp_cache_add($key, 0, self::GROUP, $ttl);
        $count = wp_cache_incr($key, 1, self::GROUP);

        // Evicted between the two calls: this hit is then the first one of a new counter.
        return false === $count ? 1 : (int) $count;
    }
}
