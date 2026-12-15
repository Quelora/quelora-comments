<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Giphy;

use RuntimeException;

/**
 * Giphy gave no usable answer: timeout, HTTP error, unreadable body, or a custom endpoint that is not an https URL.
 * The routes answer the original's 502; the reason went to the error log.
 */
final class GiphyFailure extends RuntimeException
{
}
