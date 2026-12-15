<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Remote;

use RuntimeException;

/**
 * A remote service gave no answer: timeout, refused connection, unknown host. The message names the transport
 * error only, never the URL or a credential.
 */
final class RemoteFailure extends RuntimeException
{
}
