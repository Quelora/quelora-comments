<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings;

/**
 * Operations on decoded JSON configuration trees (PHP arrays, objects decoded as associative arrays).
 *
 * `json_decode(..., true)` turns both `{}` and `[]` into an empty PHP array; the rules below say how each operation
 * treats that ambiguity.
 */
final class ConfigTree
{
    /**
     * `quelora-common/utils/deepMerge.js` (specs/data-model.md §3.3): every key of $source overrides $target; a
     * source object is merged into the target object key by key; arrays and scalars replace.
     *
     * Decision D19 resolves post configuration with this merge, so a post overrides the site field by field.
     * An empty source array is read as `{}` (keeps the target) when the target holds an object, and as `[]`
     * (replaces) otherwise. A source object over a target list replaces the list; JavaScript would attach the keys
     * to the array and then lose them when serializing, which no caller relies on.
     *
     * @param array<mixed> $target
     * @param array<mixed> $source
     *
     * @return array<mixed>
     */
    public static function merge(array $target, array $source): array
    {
        foreach ($source as $key => $value) {
            $current = $target[$key] ?? null;
            if (is_array($value) && self::isObject($value, $current)) {
                $base = is_array($current) && !self::isNonEmptyList($current) ? $current : [];
                $target[$key] = self::merge($base, $value);
                continue;
            }
            $target[$key] = $value;
        }

        return $target;
    }

    /**
     * The value at $path, or null when any segment is missing.
     *
     * @param array<mixed> $tree
     * @param list<string> $path
     */
    public static function get(array $tree, array $path): mixed
    {
        $node = $tree;
        foreach ($path as $segment) {
            if (!is_array($node) || !array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }

        return $node;
    }

    /**
     * Whether the key at $path exists, whatever its value (null included).
     *
     * @param array<mixed> $tree
     * @param list<string> $path Non-empty.
     */
    public static function has(array $tree, array $path): bool
    {
        $key = array_pop($path);
        $parent = [] === $path ? $tree : self::get($tree, $path);

        return null !== $key && is_array($parent) && array_key_exists($key, $parent);
    }

    /**
     * The tree with $value at $path, creating the intermediate objects that are missing.
     *
     * @param array<mixed> $tree
     * @param list<string> $path Non-empty.
     *
     * @return array<mixed>
     */
    public static function with(array $tree, array $path, mixed $value): array
    {
        $segment = array_shift($path);
        if (null === $segment) {
            return $tree;
        }
        if ([] === $path) {
            $tree[$segment] = $value;
            return $tree;
        }
        $child = $tree[$segment] ?? [];
        $tree[$segment] = self::with(is_array($child) ? $child : [], $path, $value);

        return $tree;
    }

    /**
     * The tree without the key at $path; unchanged when the path does not exist.
     *
     * @param array<mixed> $tree
     * @param list<string> $path Non-empty.
     *
     * @return array<mixed>
     */
    public static function without(array $tree, array $path): array
    {
        $segment = array_shift($path);
        if (null === $segment || !array_key_exists($segment, $tree)) {
            return $tree;
        }
        if ([] === $path) {
            unset($tree[$segment]);
            return $tree;
        }
        if (is_array($tree[$segment])) {
            $tree[$segment] = self::without($tree[$segment], $path);
        }

        return $tree;
    }

    /**
     * Whether a source value is a JSON object for merging purposes (see merge()).
     *
     * @param array<mixed> $value
     */
    private static function isObject(array $value, mixed $current): bool
    {
        if ([] === $value) {
            return is_array($current) && [] !== $current && !JsValue::isList($current);
        }

        return !JsValue::isList($value);
    }

    /**
     * @param array<mixed> $value
     */
    private static function isNonEmptyList(array $value): bool
    {
        return [] !== $value && JsValue::isList($value);
    }
}
