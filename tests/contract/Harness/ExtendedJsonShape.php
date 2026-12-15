<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Contract\Harness;

use stdClass;
use UnexpectedValueException;

/**
 * Reads one document of a migration package as MongoDB Extended JSON v2 in its **canonical** form, strictly, and
 * lists its field paths with their BSON types, the way the reference stack's shape recorder lists the reference
 * documents in fixtures/export/shapes.json (so the two compare directly).
 *
 * Strict means: a bare JSON number is refused (canonical mode types every number), a `$`-key object must be one of
 * the wrappers below with exactly its keys and a valid value, and unknown wrappers are refused.
 *
 * Paths: `a.b` for an object member, `a[]` for the items of an array; a Mixed subtree (`$mixed`) is typed but not
 * descended. `seen` holds the object paths outside arrays, as the recorder's `always` list does.
 */
final class ExtendedJsonShape
{
    private const INT32_MIN = -2147483648;
    private const INT32_MAX = 2147483647;

    /**
     * Parses one line and returns its shape.
     *
     * @param list<string> $mixed Paths whose content is any JSON (not descended).
     * @return array{fields: array<string, list<string>>, seen: list<string>}
     * @throws UnexpectedValueException When the line is not a canonical Extended JSON document.
     */
    public static function of(string $line, array $mixed = []): array
    {
        $document = json_decode($line, false, 512, JSON_BIGINT_AS_STRING);
        if (!$document instanceof stdClass) {
            throw new UnexpectedValueException('Not a JSON object: ' . substr($line, 0, 80));
        }
        $fields = [];
        $seen = [];
        foreach (get_object_vars($document) as $key => $value) {
            self::walk($fields, $seen, $mixed, $value, (string) $key, true);
        }
        ksort($fields);
        sort($seen);

        return [
            'fields' => array_map(static fn (array $types): array => array_values($types), $fields),
            'seen' => $seen,
        ];
    }

    /**
     * The BSON type of a decoded canonical value.
     *
     * @throws UnexpectedValueException When the value is not canonical Extended JSON.
     */
    public static function typeOf(mixed $value, string $path = '$'): string
    {
        if (null === $value) {
            return 'null';
        }
        if (is_bool($value)) {
            return 'bool';
        }
        if (is_string($value)) {
            return 'string';
        }
        if (is_int($value) || is_float($value)) {
            throw new UnexpectedValueException("{$path}: bare number {$value} (canonical mode wraps every number)");
        }
        if (is_array($value)) {
            return 'array';
        }
        if (!$value instanceof stdClass) {
            throw new UnexpectedValueException("{$path}: unexpected value");
        }
        $keys = array_keys(get_object_vars($value));
        $wrappers = array_filter($keys, static fn ($key): bool => str_starts_with((string) $key, '$'));
        if ([] === $wrappers) {
            return 'object';
        }
        if (1 !== count($keys)) {
            throw new UnexpectedValueException("{$path}: a wrapper object has extra keys: " . implode(', ', $keys));
        }

        return self::wrapper((string) $keys[0], get_object_vars($value)[$keys[0]], $path);
    }

    /**
     * @param array<string, array<string, string>> $fields
     * @param list<string>                         $seen
     * @param list<string>                         $mixed
     */
    private static function walk(
        array &$fields,
        array &$seen,
        array $mixed,
        mixed $value,
        string $path,
        bool $top
    ): void {
        $type = in_array($path, $mixed, true) ? self::mixedType($value) : self::typeOf($value, $path);
        $fields[$path][$type] = $type;
        ksort($fields[$path]);
        if ($top) {
            $seen[] = $path;
        }
        if (in_array($path, $mixed, true)) {
            return;
        }
        if ('object' === $type && $value instanceof stdClass) {
            foreach (get_object_vars($value) as $key => $item) {
                self::walk($fields, $seen, $mixed, $item, $path . '.' . $key, $top);
            }
        }
        if ('array' === $type && is_array($value)) {
            foreach ($value as $item) {
                self::walk($fields, $seen, $mixed, $item, $path . '[]', false);
            }
        }
    }

    /**
     * A Mixed subtree's own type: its content is not read.
     */
    private static function mixedType(mixed $value): string
    {
        if (is_array($value)) {
            return 'array';
        }

        return $value instanceof stdClass ? 'object' : self::typeOf($value);
    }

    /**
     * @throws UnexpectedValueException When the wrapper is unknown or its value invalid.
     */
    private static function wrapper(string $key, mixed $value, string $path): string
    {
        switch ($key) {
            case '$oid':
                self::expect(is_string($value) && 1 === preg_match('/^[0-9a-f]{24}$/', $value), $path, $key);

                return 'objectId';
            case '$date':
                $millis = $value instanceof stdClass ? get_object_vars($value) : [];
                self::expect(
                    ['$numberLong'] === array_keys($millis)
                        && is_string($millis['$numberLong'])
                        && 1 === preg_match('/^-?\d+$/', $millis['$numberLong']),
                    $path,
                    $key . ' (canonical: {"$numberLong": "<ms>"})'
                );

                return 'date';
            case '$numberInt':
                self::expect(
                    is_string($value) && 1 === preg_match('/^-?\d+$/', $value)
                        && (int) $value >= self::INT32_MIN && (int) $value <= self::INT32_MAX
                        && (string) (int) $value === $value,
                    $path,
                    $key
                );

                return 'int';
            case '$numberLong':
                self::expect(is_string($value) && 1 === preg_match('/^-?\d+$/', $value), $path, $key);

                return 'long';
            case '$numberDouble':
                self::expect(
                    is_string($value) && (in_array($value, ['NaN', 'Infinity', '-Infinity'], true)
                        || is_numeric($value)),
                    $path,
                    $key
                );

                return 'double';
            default:
                $error = new UnexpectedValueException("{$path}: unsupported Extended JSON wrapper {$key}");
                throw $error;
        }
    }

    /**
     * @throws UnexpectedValueException When the condition is false.
     */
    private static function expect(bool $valid, string $path, string $what): void
    {
        if (!$valid) {
            $error = new UnexpectedValueException("{$path}: invalid {$what}");
            throw $error;
        }
    }
}
