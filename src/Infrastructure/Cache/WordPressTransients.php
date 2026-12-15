<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Cache;

/**
 * Transients through `get_transient()` and `set_transient()`. WordPress deletes expired rows of the options table in
 * its daily `delete_expired_transients` event, and on read.
 */
final class WordPressTransients implements Transients
{
    /**
     * {@inheritDoc}
     */
    public function get(string $name): mixed
    {
        $value = get_transient($name);

        return false === $value ? null : $value;
    }

    /**
     * {@inheritDoc}
     *
     * Without a persistent object cache a transient is two rows of the options table, its value and its expiry, which
     * get_transient() reads with one query each time; one query loads them all here. With one, a single multiple get.
     */
    public function prime(array $names): void
    {
        if ([] === $names) {
            return;
        }
        if (wp_using_ext_object_cache()) {
            wp_cache_get_multiple($names, 'transient');

            return;
        }
        $options = [];
        foreach ($names as $name) {
            $options[] = '_transient_' . $name;
            $options[] = '_transient_timeout_' . $name;
        }
        wp_prime_option_caches($options);
    }

    /**
     * {@inheritDoc}
     */
    public function set(string $name, mixed $value, int $ttl): void
    {
        set_transient($name, $value, $ttl);
    }
}
