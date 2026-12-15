<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Translation;

use RuntimeException;

/**
 * Translation is not set up: switched off, a provider the plugin does not implement, or no readable key.
 */
final class TranslationUnavailable extends RuntimeException
{
}
