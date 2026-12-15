<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Giphy;

use RuntimeException;

/**
 * GIF search cannot run: no Giphy key is stored, or the stored one cannot be decrypted. The routes answer the
 * original's 503 `GIF service unavailable`.
 */
final class GiphyUnavailable extends RuntimeException
{
}
