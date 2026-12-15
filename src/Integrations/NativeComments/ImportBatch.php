<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\NativeComments;

/**
 * What one batch of the import did.
 *
 * @immutable
 */
final class ImportBatch
{
    /**
     * @param int  $lastId   The cursor to continue after: the last native comment id the batch read.
     * @param int  $imported Comments imported (their parents imported ahead of them included).
     * @param int  $skipped  Comments skipped because no text was left.
     * @param bool $more     Whether more comments may follow the cursor.
     */
    public function __construct(public int $lastId, public int $imported, public int $skipped, public bool $more)
    {
    }
}
