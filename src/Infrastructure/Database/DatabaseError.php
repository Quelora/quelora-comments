<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database;

use RuntimeException;

/**
 * Raised when a query the plugin depends on fails (the database reported an error).
 */
final class DatabaseError extends RuntimeException
{
}
