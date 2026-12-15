<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Id;

/**
 * Checks and reads ObjectId strings (specs/identifiers.md, "ObjectId").
 */
final class ObjectId
{
    private const PATTERN = '/^[0-9a-f]{24}$/D';

    /**
     * Whether a value is a stored id: exactly 24 lowercase hexadecimal characters.
     */
    public static function isValid(mixed $value): bool
    {
        return is_string($value) && 1 === preg_match(self::PATTERN, $value);
    }

    /**
     * The Unix time, in seconds, encoded in the first 4 bytes of a valid id.
     *
     * @throws InvalidObjectId When the id is not valid.
     */
    public static function timestamp(string $id): int
    {
        if (!self::isValid($id)) {
            $error = InvalidObjectId::forValue($id);
            throw $error;
        }

        /** @var array{1: int} $parts */
        $parts = unpack('N', (string) hex2bin(substr($id, 0, 8)));

        return $parts[1];
    }
}
