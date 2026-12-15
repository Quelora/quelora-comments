<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use RuntimeException;

/**
 * A document of a package that the import skips and reports (specs/data-model.md §15.2): a required field missing,
 * a value of the wrong type, a string longer than its column, an enum value outside the local list.
 */
final class SkippedDocument extends RuntimeException
{
    /**
     * @param string $field  The field at fault ('' for the whole document).
     * @param string $reason Why, in English.
     */
    public function __construct(public string $field, public string $reason)
    {
        parent::__construct('' === $field ? $reason : "{$field}: {$reason}");
    }
}
