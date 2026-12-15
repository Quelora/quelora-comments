<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Admin;

use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;

/**
 * The `cid` rewrite of the cloud adapter (specs/cloud-mode.md §3.1 item 4, decision D99). The admin app always sends
 * the pseudo-cid `local` (D45); the cloud knows the site by its real `cid`. Requests go out with the site's `cid`,
 * and every value of an answer that equals it comes back as `local`, so the admin app sees the values it sees in
 * local mode.
 */
final class LocalCid
{
    /**
     * Whether a `cid` input names this site or no site (the local rule, specs/admin-api.md §0.3); any other value is
     * refused before the call.
     *
     * @param mixed        $cid   The input as received.
     * @param list<string> $extra Values one route also accepts (`new_client` on S5).
     */
    public static function accepts(mixed $cid, array $extra = []): bool
    {
        return AdminCid::accepts($cid, $extra);
    }

    /**
     * A body with every string equal to the site's `cid` replaced by `local`, at any depth (`cid` fields, the `cids`
     * of the statistics, the echoed query of the post list).
     */
    public static function inAnswer(mixed $value, string $cid): mixed
    {
        if (is_string($value)) {
            return $value === $cid ? AdminCid::LOCAL : $value;
        }
        if (!is_array($value)) {
            return $value;
        }

        return array_map(static fn (mixed $item): mixed => self::inAnswer($item, $cid), $value);
    }
}
