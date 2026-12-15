<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

use RuntimeException;

/**
 * An export step that cannot be done: the storage folder cannot be created or written, the ZIP cannot be built, or a
 * collection's source is gone. The message is English, without paths or data, and reaches the export status.
 */
final class ExportFailure extends RuntimeException
{
    /**
     * A failure with its English message.
     */
    public static function because(string $message): self
    {
        return new self($message);
    }
}
