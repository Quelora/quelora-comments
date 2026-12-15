<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

use Quelora\Comments\Cloud\Export\Documents\DocumentMapper;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use wpdb;

/**
 * A collection read from one plugin table in `_id` order, the cursor being the last `_id`; optionally only the rows
 * whose column has a value (`visible = 1` for the derived `profilecomments`), and with the rows of a child table
 * (`<parent column>` and `position`) for each batch, read in one query.
 */
final class TableSource implements ExportSource
{
    /**
     * @param wpdb                         $db         Database access.
     * @param TableRegistry                $tables     Table names of the site.
     * @param string                       $collection The collection's name.
     * @param string                       $table      The table's base name (TableRegistry).
     * @param DocumentMapper               $mapper     Row → document.
     * @param array{0: string, 1: string}|null $children The child table's base name and its parent column.
     * @param array{0: string, 1: int}|null $where     Only rows whose column has this value.
     */
    public function __construct(
        private wpdb $db,
        private TableRegistry $tables,
        private string $collection,
        private string $table,
        private DocumentMapper $mapper,
        private ?array $children = null,
        private ?array $where = null
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function collection(): string
    {
        return $this->collection;
    }

    /**
     * {@inheritDoc}
     */
    public function count(): int
    {
        $wpdb = $this->db;
        $table = $this->tables->name($this->table);
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- the export reads the plugin's own tables, uncached.
        $count = null === $this->where
            ? $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table))
            : $wpdb->get_var(
                $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE %i = %d', $table, $this->where[0], $this->where[1])
            );
        // phpcs:enable
        $this->failOnError($table);

        return (int) $count;
    }

    /**
     * {@inheritDoc}
     */
    public function batch(string $after, int $limit): ExportBatch
    {
        $wpdb = $this->db;
        $table = $this->tables->name($this->table);
        $limit = max(1, $limit);
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- the export reads the plugin's own tables, uncached.
        $rows = null === $this->where
            ? $wpdb->get_results(
                $wpdb->prepare('SELECT * FROM %i WHERE _id > %s ORDER BY _id LIMIT %d', $table, $after, $limit),
                ARRAY_A
            )
            : $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE _id > %s AND %i = %d ORDER BY _id LIMIT %d',
                    $table,
                    $after,
                    $this->where[0],
                    $this->where[1],
                    $limit
                ),
                ARRAY_A
            );
        // phpcs:enable
        $this->failOnError($table);
        /** @var list<array<string, string|null>> $rows */
        $rows = is_array($rows) ? $rows : [];
        if ([] === $rows) {
            return new ExportBatch([], $after, false);
        }

        $children = $this->childrenOf(array_map(static fn (array $row): string => (string) $row['_id'], $rows));
        $documents = [];
        foreach ($rows as $row) {
            $documents[] = $this->mapper->document($row, $children[(string) $row['_id']] ?? []);
        }

        return new ExportBatch($documents, (string) $rows[count($rows) - 1]['_id'], count($rows) >= $limit);
    }

    /**
     * The child rows of the batch's rows, by parent `_id`, each list in `position` order.
     *
     * @param list<string> $ids
     * @return array<string, list<array<string, string|null>>>
     * @throws DatabaseError
     */
    private function childrenOf(array $ids): array
    {
        if (null === $this->children) {
            return [];
        }
        [$base, $parent] = $this->children;
        $wpdb = $this->db;
        $table = $this->tables->name($base);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the export reads the plugin's own tables, uncached.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE %i IN (' . implode(', ', array_fill(0, count($ids), '%s'))
                . ') ORDER BY %i, position',
                array_merge([$table, $parent], $ids, [$parent])
            ),
            ARRAY_A
        );
        $this->failOnError($table);
        $byParent = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            /** @var array<string, string|null> $row */
            $byParent[(string) $row[$parent]][] = $row;
        }

        return $byParent;
    }

    /**
     * @throws DatabaseError When the last statement failed.
     */
    private function failOnError(string $table): void
    {
        $wpdb = $this->db;
        if ('' !== $wpdb->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; the job log keeps it.
            throw new DatabaseError(sprintf('Could not read %1$s: %2$s', $table, $wpdb->last_error));
        }
    }
}
