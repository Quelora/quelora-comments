<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Jobs;

use InvalidArgumentException;

/**
 * Raised when code enqueues a job type nobody registered: a programming error.
 */
final class UnknownJobType extends InvalidArgumentException
{
    /**
     * The error for one type.
     */
    public static function named(string $type): self
    {
        return new self(sprintf('No handler is registered for job type "%s".', $type));
    }
}
