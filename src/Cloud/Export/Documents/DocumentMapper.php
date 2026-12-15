<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export\Documents;

/**
 * Turns one row of a plugin table into the document of its Mongo collection (specs/data-model.md §15.1): Mongo field
 * names, nested objects rebuilt from the flattened columns, Extended JSON values (ExtendedJson), the defaults of the
 * fields the plugin does not store, and neither the local-only columns nor `cid`.
 */
interface DocumentMapper
{
    /**
     * The document of a row.
     *
     * @param array<string, string|null>             $row      The row, as `$wpdb` returns it (every value text or
     *                                                         NULL).
     * @param list<array<string, string|null>>        $children The rows of the row's child table, in `position`
     *                                                         order (comments: translations; reports: entries); empty
     *                                                         for the other collections.
     * @return array<string, mixed>
     */
    public function document(array $row, array $children): array;
}
