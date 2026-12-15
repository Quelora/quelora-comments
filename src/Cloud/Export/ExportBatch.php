<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

/**
 * One batch of a collection: its documents (Extended JSON values, ExtendedJson), the cursor of its last one and
 * whether more may follow.
 *
 * @immutable
 */
final class ExportBatch
{
    /**
     * @param list<array<string, mixed>> $documents The documents.
     * @param string                     $last      The cursor to continue after; the input cursor when empty.
     * @param bool                       $more      Whether another batch may hold documents.
     */
    public function __construct(public array $documents, public string $last, public bool $more)
    {
    }
}
