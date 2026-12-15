<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository;

use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Id\InvalidObjectId;
use Quelora\Comments\Infrastructure\Id\ObjectId;

/**
 * Checks values before they are written (specs/data-model.md §1.2): ids are lowercase 24-hex and enum columns hold
 * one of their listed values. MySQL would accept anything that fits the column, so this is the only enforcement.
 */
final class Guard
{
    /**
     * @throws InvalidObjectId When the value is not a stored ObjectId.
     */
    public static function objectId(string $value): string
    {
        if (!ObjectId::isValid($value)) {
            $error = InvalidObjectId::forValue($value);
            throw $error;
        }

        return $value;
    }

    /**
     * @throws InvalidObjectId When the value is neither null nor a stored ObjectId.
     */
    public static function nullableObjectId(?string $value): ?string
    {
        return null === $value ? null : self::objectId($value);
    }

    /**
     * @param string       $field   Column name, for the message.
     * @param list<string> $allowed The enum's values.
     * @throws InvalidArgumentException When the value is not one of the allowed values.
     */
    public static function oneOf(string $field, string $value, array $allowed): string
    {
        if (!in_array($value, $allowed, true)) {
            $message = sprintf('Invalid %1$s "%2$s"; expected one of %3$s.', $field, $value, implode(', ', $allowed));
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A programming error, never output.
            throw new InvalidArgumentException($message);
        }

        return $value;
    }

    /**
     * @param string            $field   Column name, for the message.
     * @param list<string>      $allowed The enum's values.
     * @throws InvalidArgumentException When the value is neither null nor one of the allowed values.
     */
    public static function nullableOneOf(string $field, ?string $value, array $allowed): ?string
    {
        return null === $value ? null : self::oneOf($field, $value, $allowed);
    }
}
