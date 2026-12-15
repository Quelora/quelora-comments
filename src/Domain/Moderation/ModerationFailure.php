<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation;

use RuntimeException;

/**
 * A moderation provider could not give a verdict (network error, unexpected answer).
 */
final class ModerationFailure extends RuntimeException
{
}
