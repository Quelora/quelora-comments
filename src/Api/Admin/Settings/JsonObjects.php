<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Settings;

use Quelora\Comments\Infrastructure\Settings\JsValue;
use stdClass;

/**
 * Restores the JSON objects of a configuration tree read from an option. Decoded into PHP arrays, an empty object
 * and an empty list look the same, and wp_json_encode() writes both as `[]`; the settings screens spread and index
 * these values as objects (`{...prev.config.giphy}`, `providerDetails[provider]`), so the admin API writes every
 * empty value as `{}` except under the keys that hold lists.
 */
final class JsonObjects
{
    /** Keys whose values are lists in the original's trees (specs/admin-api.md §4.2, §4.3). */
    private const LIST_KEYS = [
        'allowedOrigins',
        'banned_words',
        'communityPlugins',
        'enterpriseModules',
        'languages',
        'providers',
        'tags',
    ];

    /**
     * A tree for the response: lists stay arrays, every other array becomes an object.
     *
     * @param array<mixed> $tree
     */
    public static function of(array $tree): stdClass
    {
        $object = new stdClass();
        foreach ($tree as $key => $value) {
            $object->{(string) $key} = self::value($value, (string) $key);
        }

        return $object;
    }

    /**
     * @param mixed  $value A decoded JSON value.
     * @param string $key   The key it is stored under.
     */
    private static function value(mixed $value, string $key): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $isList = [] === $value ? in_array($key, self::LIST_KEYS, true) : JsValue::isList($value);
        if (!$isList) {
            return self::of($value);
        }

        return array_map(static fn (mixed $item): mixed => self::value($item, ''), $value);
    }
}
