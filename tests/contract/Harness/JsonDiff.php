<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Contract\Harness;

use stdClass;

/**
 * Structural comparison of two decoded JSON values, reporting every difference with its path.
 *
 * Object key order is ignored (it carries no meaning in JSON); array order and length are not. A renamed field
 * shows up as one "missing" and one "unexpected" line, both naming the field.
 */
final class JsonDiff
{
    /**
     * Lists the differences between the expected and the actual value; empty when they are equal.
     *
     * @return list<string>
     */
    public static function compare(mixed $expected, mixed $actual, string $path = '$'): array
    {
        if ($expected instanceof stdClass && $actual instanceof stdClass) {
            return self::compareObjects($expected, $actual, $path);
        }
        if (is_array($expected) && is_array($actual)) {
            return self::compareArrays($expected, $actual, $path);
        }
        if (self::type($expected) !== self::type($actual)) {
            return [sprintf(
                '%s: expected %s %s, got %s %s',
                $path,
                self::type($expected),
                self::show($expected),
                self::type($actual),
                self::show($actual)
            )];
        }
        // JSON has one number type: 1 and 1.0 are the same value (Node writes 1 where PHP may write 1.0).
        $equal = 'number' === self::type($expected) ? $expected == $actual : $expected === $actual;
        if (!$equal) {
            return [sprintf('%s: expected %s, got %s', $path, self::show($expected), self::show($actual))];
        }

        return [];
    }

    /**
     * @return list<string>
     */
    private static function compareObjects(stdClass $expected, stdClass $actual, string $path): array
    {
        $expectedProperties = get_object_vars($expected);
        $actualProperties = get_object_vars($actual);
        $differences = [];

        foreach ($expectedProperties as $key => $value) {
            $child = self::child($path, (string) $key);
            if (!array_key_exists($key, $actualProperties)) {
                $differences[] = sprintf('%s: missing (expected %s)', $child, self::show($value));
                continue;
            }
            array_push($differences, ...self::compare($value, $actualProperties[$key], $child));
        }
        foreach ($actualProperties as $key => $value) {
            if (!array_key_exists($key, $expectedProperties)) {
                $child = self::child($path, (string) $key);
                $differences[] = sprintf('%s: unexpected (got %s)', $child, self::show($value));
            }
        }

        return $differences;
    }

    /**
     * @param array<int|string, mixed> $expected
     * @param array<int|string, mixed> $actual
     * @return list<string>
     */
    private static function compareArrays(array $expected, array $actual, string $path): array
    {
        $differences = [];
        if (count($expected) !== count($actual)) {
            $differences[] = sprintf('%s: expected %d items, got %d', $path, count($expected), count($actual));
        }
        $common = min(count($expected), count($actual));
        $expectedItems = array_values($expected);
        $actualItems = array_values($actual);
        for ($index = 0; $index < $common; $index++) {
            array_push(
                $differences,
                ...self::compare($expectedItems[$index], $actualItems[$index], sprintf('%s[%d]', $path, $index))
            );
        }

        return $differences;
    }

    private static function child(string $path, string $key): string
    {
        return 1 === preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*\z/', $key)
            ? $path . '.' . $key
            : $path . '[' . json_encode($key) . ']';
    }

    private static function type(mixed $value): string
    {
        return match (true) {
            null === $value => 'null',
            is_bool($value) => 'boolean',
            is_int($value), is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) => 'array',
            default => 'object',
        };
    }

    private static function show(mixed $value): string
    {
        $json = (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return strlen($json) > 80 ? substr($json, 0, 77) . '...' : $json;
    }
}
