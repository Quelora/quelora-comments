<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

use RuntimeException;

/**
 * No secret to sign user tokens with: in cloud mode, the cloud widget secret is missing or no longer decrypts. The
 * mint endpoint answers 500; the Cloud tab asks for the connection string again.
 */
final class TokenKeyUnavailable extends RuntimeException
{
}
