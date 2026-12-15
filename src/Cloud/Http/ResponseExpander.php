<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Http;

use JsonException;
use stdClass;

/**
 * Decodes a cloud body and expands the cloud's dictionary compression
 * (`ref/quelora-common/middlewares/responseCompressor.js`): a body `{"data": …, "dictionary": {"0": "success", …}}`
 * whose object keys were replaced by numbers becomes the original body, as the cloud dashboard's `deserializeData()`
 * does. Keys the dictionary does not name stay as they are (the compressor leaves the inside of non-plain objects
 * alone). Any other body is decoded unchanged.
 *
 * The JSON is decoded with objects first: a compressed object's keys are `"0"`, `"1"`, …, which a decode to arrays
 * would turn into a list. The result is plain PHP arrays, except that an empty object below the top stays an empty
 * stdClass: the admin adapter passes bodies through to the browser, which must still see `{}` there, not `[]`.
 */
final class ResponseExpander
{
    /**
     * The plain body, or null when the text is not a JSON object or array.
     *
     * @return array<mixed>|null
     */
    public static function decode(string $json): ?array
    {
        try {
            $value = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_object($value) && !is_array($value)) {
            return null;
        }
        $dictionary = [];
        if ($value instanceof stdClass && self::isCompressed($value)) {
            foreach (get_object_vars($value->dictionary) as $short => $long) {
                if (is_string($long)) {
                    $dictionary[(string) $short] = $long;
                }
            }
            $value = $value->data;
        }
        $plain = self::restore($value, $dictionary);

        return is_array($plain) ? $plain : [];
    }

    /**
     * Whether a body is a compressed one: exactly `data` and an object `dictionary`.
     */
    private static function isCompressed(stdClass $body): bool
    {
        $members = get_object_vars($body);

        return 2 === count($members) && array_key_exists('data', $members)
            && ($members['dictionary'] ?? null) instanceof stdClass;
    }

    /**
     * One value as arrays, with its object keys restored; an empty object below the top stays an object.
     *
     * @param array<string, string> $dictionary Short key => original key.
     */
    private static function restore(mixed $value, array $dictionary, bool $top = true): mixed
    {
        if (is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::restore($item, $dictionary, false), $value);
        }
        if (!$value instanceof stdClass) {
            return $value;
        }
        if (!$top && [] === get_object_vars($value)) {
            return new stdClass();
        }
        $restored = [];
        foreach (get_object_vars($value) as $key => $item) {
            $restored[$dictionary[(string) $key] ?? (string) $key] = self::restore($item, $dictionary, false);
        }

        return $restored;
    }
}
