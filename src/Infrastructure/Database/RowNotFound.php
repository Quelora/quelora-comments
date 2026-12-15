<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database;

use RuntimeException;

/**
 * An operation that needs an existing row did not find it (for example `hide` on an unknown comment).
 *
 * The message is the one the original code throws (`Comment not found`), so the API layer can reuse it.
 */
final class RowNotFound extends RuntimeException
{
}
