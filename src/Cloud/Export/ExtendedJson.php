<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Id\InvalidObjectId;
use JsonException;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use stdClass;

/**
 * Values of a migration package's documents in MongoDB Extended JSON v2, **canonical** mode (specs/migration-format.md
 * "Package layout"): every value keeps its BSON type, so the cloud loads the documents with `mongoimport` or the
 * official drivers and stores the types it would have stored itself.
 *
 * Numbers follow the rule the cloud's Node.js driver applies to a JavaScript number, since every number of the cloud's
 * models is one: an integral value within the 32-bit range is an `int`, anything else a `double`. A counter `0` is
 * `{"$numberInt": "0"}`, a score `0.25` `{"$numberDouble": "0.25"}`, a score `0` `{"$numberInt": "0"}`, exactly as the
 * reference database holds them (`trust.score`, `ranking_score`).
 */
final class ExtendedJson
{
    private const INT32_MIN = -2147483648;

    private const INT32_MAX = 2147483647;

    private const OID = '/^[0-9a-f]{24}$/D';

    /**
     * An ObjectId.
     *
     * @return array{'$oid': string}
     * @throws InvalidArgumentException When the value is not 24 lowercase hexadecimal digits.
     */
    public static function oid(string $value): array
    {
        if (1 !== preg_match(self::OID, $value)) {
            $invalid = InvalidObjectId::forValue($value);
            throw $invalid;
        }

        return ['$oid' => $value];
    }

    /**
     * An ObjectId, or null for a NULL column.
     *
     * @return array{'$oid': string}|null
     */
    public static function oidOrNull(?string $value): ?array
    {
        return null === $value ? null : self::oid($value);
    }

    /**
     * A date from a `datetime(3)` column (UTC): `{"$date": {"$numberLong": "<milliseconds>"}}`.
     *
     * @return array{'$date': array{'$numberLong': string}}
     * @throws InvalidArgumentException When the value is not a MySQL datetime.
     */
    public static function date(string $value): array
    {
        return ['$date' => ['$numberLong' => (string) SqlDateTime::toMilliseconds($value)]];
    }

    /**
     * A date, or null for a NULL column.
     *
     * @return array{'$date': array{'$numberLong': string}}|null
     */
    public static function dateOrNull(?string $value): ?array
    {
        return null === $value ? null : self::date($value);
    }

    /**
     * A number as the cloud's driver stores a JavaScript number with this value.
     *
     * @param int|float|string $value A PHP number, or a numeric column as the database returns it.
     * @return array{'$numberInt': string}|array{'$numberDouble': string}
     * @throws InvalidArgumentException When a string is not numeric.
     */
    public static function number(int|float|string $value): array
    {
        if (is_string($value)) {
            if (!is_numeric($value)) {
                throw new InvalidArgumentException('Not a number.');
            }
            $integral = 1 === preg_match('/^-?\d+$/D', $value) && self::fitsInt32Text($value);
            $value = $integral ? (int) $value : (float) $value;
        }
        if (is_int($value) && $value >= self::INT32_MIN && $value <= self::INT32_MAX) {
            return ['$numberInt' => (string) $value];
        }
        $double = (float) $value;
        $integral = is_finite($double) && floor($double) === $double;
        if ($integral && $double >= self::INT32_MIN && $double <= self::INT32_MAX) {
            return ['$numberInt' => (string) (int) $double];
        }

        return ['$numberDouble' => self::doubleText($double)];
    }

    /**
     * A boolean column (`tinyint(1)`).
     */
    public static function bool(int|string $value): bool
    {
        return 0 !== (int) $value;
    }

    /**
     * A value decoded from a JSON column (a Mongo `Mixed` or array of scalars), with its numbers typed as the cloud
     * stores them and its objects kept as objects, empty ones included.
     *
     * @throws InvalidArgumentException When the value holds something JSON cannot (never from json_decode()).
     */
    public static function mixed(mixed $value): mixed
    {
        if (null === $value || is_bool($value) || is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return self::number($value);
        }
        if ($value instanceof stdClass) {
            $object = new stdClass();
            foreach (get_object_vars($value) as $key => $item) {
                $object->{$key} = self::mixed($item);
            }

            return $object;
        }
        if (is_array($value)) {
            return array_map([self::class, 'mixed'], array_values($value));
        }
        throw new InvalidArgumentException('Not a JSON value.');
    }

    /**
     * Decodes a JSON column, objects as stdClass (so `{}` stays an object), and types it with mixed(); null for NULL.
     *
     * @throws JsonException When the column does not hold JSON.
     */
    public static function column(?string $json): mixed
    {
        if (null === $json) {
            return null;
        }

        return self::mixed(json_decode($json, false, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * One line of a `.jsonl` file: the document as UTF-8 JSON, slashes and Unicode unescaped, then `\n`.
     *
     * @param array<string, mixed> $document
     * @throws JsonException When a string is not valid UTF-8.
     */
    public static function line(array $document): string
    {
        return json_encode(
            $document,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR
        ) . "\n";
    }

    /**
     * The text of a double: the shortest form that reads back as the same value, with `.0` on integral values as in
     * the specification's examples; `NaN`, `Infinity` and `-Infinity` spelled as the specification spells them.
     */
    private static function doubleText(float $value): string
    {
        if (is_nan($value)) {
            return 'NaN';
        }
        if (is_infinite($value)) {
            return $value > 0 ? 'Infinity' : '-Infinity';
        }
        $text = json_encode($value, JSON_PRESERVE_ZERO_FRACTION);

        return is_string($text) ? $text : (string) $value;
    }

    /**
     * Whether a string of digits fits in 32 bits (compared as text, so a 64-bit value never overflows a PHP int).
     */
    private static function fitsInt32Text(string $digits): bool
    {
        $negative = str_starts_with($digits, '-');
        $magnitude = ltrim($negative ? substr($digits, 1) : $digits, '0');
        $limit = $negative ? '2147483648' : '2147483647';

        return strlen($magnitude) < strlen($limit)
            || (strlen($magnitude) === strlen($limit) && strcmp($magnitude, $limit) <= 0);
    }
}
