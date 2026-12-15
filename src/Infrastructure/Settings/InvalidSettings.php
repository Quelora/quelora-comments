<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings;

use InvalidArgumentException;

/**
 * Raised when a configuration tree sent for saving breaks a rule of the original validators.
 *
 * The message is the original's, word for word: the admin app shows it and parses `module.field` patterns out of it
 * (specs/admin-api.md S2). It may quote submitted values, so the API layer escapes it like any other output.
 */
final class InvalidSettings extends InvalidArgumentException
{
    /**
     * The error carrying one of the original validator messages.
     */
    public static function because(string $message): self
    {
        return new self($message);
    }
}
