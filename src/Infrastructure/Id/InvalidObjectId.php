<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Id;

use InvalidArgumentException;

/**
 * Thrown when a value that must be an ObjectId is not one.
 */
final class InvalidObjectId extends InvalidArgumentException
{
    public static function forValue(string $value): self
    {
        $shown = strlen($value) > 40 ? substr($value, 0, 40) . '…' : $value;

        return new self(sprintf('Not an ObjectId: "%s".', $shown));
    }
}
