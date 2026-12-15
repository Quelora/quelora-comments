<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\RateLimit;

/**
 * Counters in APCu, the PHP process manager's shared memory, for sites without a persistent object cache (decision
 * D140): counting there costs no database write. APCu is per server, so on several web servers each counts its own
 * share of an address's reads, and it is emptied when PHP restarts; both only make the limits looser.
 *
 * Every key starts with a prefix of the site (several WordPress sites may share one PHP pool).
 */
final class ApcuCounters implements CounterStore
{
    /**
     * @param string $prefix Distinguishes this site's keys from other sites' on the same server.
     */
    public function __construct(private string $prefix)
    {
    }

    /**
     * Whether APCu is loaded and enabled for this request (`apc.enabled`, and `apc.enable_cli` on the command line).
     */
    public static function available(): bool
    {
        return function_exists('apcu_enabled') && apcu_enabled();
    }

    /**
     * {@inheritDoc}
     *
     * apcu_add() creates the counter with its lifetime only when it is missing, then apcu_inc() adds atomically. A
     * counter that cannot be read (memory full) counts as this one request, so a full cache never refuses anyone.
     */
    public function increment(string $key, int $ttl): int
    {
        $key = $this->prefix . $key;
        apcu_add($key, 0, $ttl);
        $count = apcu_inc($key);

        return is_int($count) ? $count : 1;
    }
}
