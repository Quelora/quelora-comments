<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Imports;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the import's own map; it must be read as stored.

/**
 * `quelora_comment_imports` (migration 7): which native WordPress comments the importer handled, and the Quelora
 * comment each one became. The primary key on the source id is the import's idempotency: a native comment is mapped
 * once, in the transaction that stores its Quelora comment.
 */
final class CommentImportRepository extends Repository
{
    /**
     * @param wpdb          $db     WordPress database access.
     * @param TableRegistry $tables Table names of the current site.
     * @param Clock         $clock  Time of `created_at`.
     */
    public function __construct(wpdb $db, TableRegistry $tables, private Clock $clock)
    {
        parent::__construct($db, $tables);
    }

    /**
     * How a native comment was handled, or null when the importer has not handled it yet.
     *
     * @throws DatabaseError
     */
    public function find(int $sourceId): ?ImportedComment
    {
        $table = $this->table(TableRegistry::COMMENT_IMPORTS);
        $wpdb = $this->db;
        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT source_id, comment_id FROM %i WHERE source_id = %d', $table, $sourceId),
            ARRAY_A
        );
        $row = $this->oneRow($row, $table);
        if (null === $row) {
            return null;
        }
        $commentId = $row['comment_id'] ?? null;

        return new ImportedComment($sourceId, is_string($commentId) && '' !== $commentId ? $commentId : null);
    }

    /**
     * Records a native comment as handled: imported as `$commentId`, or skipped (null) when it had nothing to
     * import. Call it in the transaction that stores the comment.
     *
     * @throws DuplicateRow  On `PRIMARY`: the comment was handled already (by another run).
     * @throws DatabaseError
     */
    public function record(int $sourceId, ?string $commentId): void
    {
        $this->insertRow(TableRegistry::COMMENT_IMPORTS, [
            'source_id' => $sourceId,
            'comment_id' => Guard::nullableObjectId($commentId),
            'created_at' => SqlDateTime::fromMilliseconds($this->clock->milliseconds()),
        ]);
    }
}
// phpcs:enable
