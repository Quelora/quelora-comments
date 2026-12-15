<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Translation;

use RuntimeException;

/**
 * A translation or language detection provider gave no usable answer: no answer within the timeout, an HTTP error,
 * an unreadable body. The message names the provider and the failure, never the key or the text.
 */
final class TranslationFailure extends RuntimeException
{
}
