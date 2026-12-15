<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Contract\Harness;

use stdClass;

/**
 * Detects and expands the `{data, dictionary}` envelope of the original API's response compressor.
 *
 * Mirrors expand() of the fixture recorder (reference stack, not part of this repository). The plugin always
 * answers plain JSON; expanding here lets the harness compare a compressed body too, and report the envelope type it
 * found.
 */
final class Envelope
{
    public const PLAIN = 'plain';
    public const COMPRESSED = 'compressed';

    /**
     * Returns the envelope type and the expanded body.
     *
     * @return array{0: string, 1: mixed} [envelope type, expanded body]
     */
    public static function expand(mixed $body): array
    {
        if (
            !$body instanceof stdClass
            || !property_exists($body, 'data')
            || !isset($body->dictionary)
            || !$body->dictionary instanceof stdClass
        ) {
            return [self::PLAIN, $body];
        }

        /** @var array<string, mixed> $dictionary */
        $dictionary = get_object_vars($body->dictionary);

        return [self::COMPRESSED, self::rename($body->data, $dictionary)];
    }

    /**
     * Replaces numeric keys with their original names, recursively.
     *
     * @param array<string, mixed> $dictionary
     */
    private static function rename(mixed $value, array $dictionary): mixed
    {
        if (is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::rename($item, $dictionary), $value);
        }
        if (!$value instanceof stdClass) {
            return $value;
        }

        $result = new stdClass();
        foreach (get_object_vars($value) as $key => $item) {
            $name = $dictionary[(string) $key] ?? $key;
            $result->{(string) $name} = self::rename($item, $dictionary);
        }

        return $result;
    }
}
