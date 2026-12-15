<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Package;

use stdClass;

/**
 * Image paths between the site and a migration package (specs/gamification.md §10.3): the site names an image of its
 * asset folder `/gamification/<file>`, the cloud `/assets/gamification/<cid>/<file>`, and the package ships the file
 * as `gamification/assets/<file>`. The export rewrites the site's form to the cloud's; the import rewrites the
 * cloud's (or the site's) form to the path the file got on this site.
 */
final class AssetPaths
{
    /** The package folder of the images. */
    public const DIRECTORY = 'gamification/assets/';

    /** An image path of the site's asset folder (AssetFolder::PATH, as it appears anywhere in a value). */
    private const LOCAL = '#^/gamification/([0-9a-f]{32}\.(?:png|gif|webp|jpe?g))$#D';

    /** An image path of a package: the cloud's form or the site's. */
    private const PACKAGE = '#^/(?:assets/gamification/[A-Za-z0-9_-]{1,64}|gamification)/'
        . '([A-Za-z0-9][A-Za-z0-9._-]{0,190})$#D';

    /**
     * The cloud's form of a site path; any other value as it is.
     */
    public static function toCloud(?string $path, string $cid): ?string
    {
        if (null === $path || 1 !== preg_match(self::LOCAL, $path, $match)) {
            return $path;
        }

        return '/assets/gamification/' . $cid . '/' . $match[1];
    }

    /**
     * The file name a path of a package names, or null when it names none.
     */
    public static function fileOf(?string $path): ?string
    {
        if (null === $path || 1 !== preg_match(self::PACKAGE, $path, $match)) {
            return null;
        }

        return $match[1];
    }

    /**
     * A value of a `Mixed` field (item and inventory `metadata`) with every string an image path rewritten: objects
     * and lists are walked, other values kept.
     *
     * @param callable(string): string $rewrite
     */
    public static function walk(mixed $value, callable $rewrite): mixed
    {
        if (is_string($value)) {
            return $rewrite($value);
        }
        if ($value instanceof stdClass) {
            $copy = new stdClass();
            foreach (get_object_vars($value) as $key => $item) {
                $copy->{$key} = self::walk($item, $rewrite);
            }

            return $copy;
        }
        if (is_array($value)) {
            $copy = [];
            foreach ($value as $key => $item) {
                $copy[$key] = self::walk($item, $rewrite);
            }

            return $copy;
        }

        return $value;
    }
}
