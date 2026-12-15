<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Admin;

/**
 * The `cid` of the admin API (specs/admin-api.md §0.3, decision D45). One tenant per site: the API answers with the
 * pseudo-cid `local` and accepts a `cid` input only when it names this site or no site at all.
 *
 * Controllers check their `cid` inputs themselves, where their original did: the status and body of a refusal, and
 * whether a missing `cid` is a 400 first, differ per endpoint.
 */
final class AdminCid
{
    /** The pseudo-cid the API returns wherever the original returned a `cid`. */
    public const LOCAL = 'local';

    /** Values that name this site or no site. */
    private const ACCEPTED = ['', 'all', 'null', self::LOCAL];

    /**
     * Whether a `cid` input is accepted: absent, empty, `all`, `null` or `local`.
     *
     * @param mixed        $cid   The input as received (query, body or path).
     * @param list<string> $extra Further accepted values of one endpoint (`new_client` on the toxicity test).
     */
    public static function accepts(mixed $cid, array $extra = []): bool
    {
        if (null === $cid) {
            return true;
        }

        return is_string($cid) && in_array($cid, [...self::ACCEPTED, ...$extra], true);
    }
}
