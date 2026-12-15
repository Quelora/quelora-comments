<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions;

use RuntimeException;

/**
 * An extension could not be turned on: it is unknown, or its migrations failed or are running in another request.
 * The message names the extension and the cause, never personal data; the extension stays off.
 */
final class ExtensionFailure extends RuntimeException
{
}
