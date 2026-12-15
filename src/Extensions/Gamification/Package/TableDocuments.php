<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Package;

use Closure;
use Quelora\Comments\Cloud\Export\ExportBatch;
use Quelora\Comments\Cloud\Export\ExportSource;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\TableAccess;
use wpdb;

/**
 * One gamification collection of a migration package, read from its table in `_id` order (the cursor is the last
 * `_id`), each row mapped by ExportDocuments.
 */
final class TableDocuments extends TableAccess implements ExportSource
{
    /** @var Closure(array<string, string|null>): array<string, mixed> */
    private Closure $document;

    /**
     * @param string                                                   $collection The collection's name.
     * @param string                                                   $base       The table's base name.
     * @param Closure(array<string, string|null>): array<string, mixed> $document  Row → document.
     */
    public function __construct(
        wpdb $db,
        GamificationTables $tables,
        private string $collection,
        private string $base,
        Closure $document
    ) {
        parent::__construct($db, $tables);
        $this->document = $document;
    }

    public function collection(): string
    {
        return $this->collection;
    }

    public function count(): int
    {
        $wpdb = $this->db;
        $table = $this->table($this->base);
        $row = $this->row($wpdb->prepare('SELECT COUNT(*) AS n FROM %i', $table), $table);

        return (int) ($row['n'] ?? 0);
    }

    public function batch(string $after, int $limit): ExportBatch
    {
        $wpdb = $this->db;
        $table = $this->table($this->base);
        $limit = max(1, $limit);
        /** @var list<array<string, string|null>> $rows */
        $rows = $this->rows(
            $wpdb->prepare('SELECT * FROM %i WHERE _id > %s ORDER BY _id LIMIT %d', $table, $after, $limit),
            $table
        );
        if ([] === $rows) {
            return new ExportBatch([], $after, false);
        }

        return new ExportBatch(
            array_map($this->document, $rows),
            (string) $rows[count($rows) - 1]['_id'],
            count($rows) >= $limit
        );
    }
}
