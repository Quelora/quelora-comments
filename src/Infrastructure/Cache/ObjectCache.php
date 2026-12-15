<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Cache;

/**
 * The key-value cache the plugin's cache layer runs on (decision D70): the WordPress object cache in production, an
 * in-memory double in tests.
 *
 * Values are never null, so null means "not cached". Whether the backend survives the request decides how the
 * layers above use it: only a persistent backend may hold cached pages and rate-limit counters, because without one
 * the WordPress object cache lives for one request and every count would start from zero.
 */
interface ObjectCache
{
    /**
     * Whether stored values outlive the current request (a Redis or Memcached drop-in).
     */
    public function isPersistent(): bool;

    /**
     * The stored value, or null when the key is missing or expired.
     */
    public function get(string $key): mixed;

    /**
     * Stores a value, replacing any previous one.
     *
     * @param mixed $value Any non-null value the backend can serialize.
     * @param int   $ttl   Seconds until it expires; 0 for no expiry (the backend may still evict it).
     */
    public function set(string $key, mixed $value, int $ttl): void;

    /**
     * Stores a value only if the key is missing; returns whether it was stored. Atomic on persistent backends, so two
     * requests racing to create the same key agree on one value.
     *
     * @param mixed $value Any non-null value the backend can serialize.
     * @param int   $ttl   Seconds until it expires; 0 for no expiry.
     */
    public function add(string $key, mixed $value, int $ttl): bool;

    /**
     * Adds one to a counter and returns the new count, starting a missing counter at 1 with the given lifetime.
     * The lifetime is set only when the counter is created, so a fixed window ends on time however often it is hit.
     *
     * @param int $ttl Seconds until a newly created counter expires.
     */
    public function increment(string $key, int $ttl): int;
}
