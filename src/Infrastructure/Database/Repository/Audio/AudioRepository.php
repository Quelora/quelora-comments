<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Audio;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table; caching is the domain layer's choice.

/**
 * `quelora_comment_audios`: the recordings of audio comments, one per comment (plan specs/audio-comments.md §7). The
 * writes run inside the caller's transaction (the comment's creation, its author's delete, a rejection, an
 * erasure), so a recording never outlives its comment's `hasAudio`.
 */
final class AudioRepository extends Repository
{
    /**
     * @param wpdb              $db     WordPress database access.
     * @param TableRegistry     $tables Table names of the current site.
     * @param ObjectIdGenerator $ids    `_id` source.
     * @param Clock             $clock  Time source for `created_at`.
     */
    public function __construct(
        wpdb $db,
        TableRegistry $tables,
        private ObjectIdGenerator $ids,
        private Clock $clock
    ) {
        parent::__construct($db, $tables);
    }

    /**
     * Stores a comment's recording.
     *
     * @param string $audioData The recording, base64 without a `data:` prefix.
     * @param string $audioHash The seal, SHA-1 in lowercase hex.
     * @param int    $bytes     The decoded size.
     * @throws DuplicateRow  When the comment already has one.
     * @throws DatabaseError
     */
    public function insert(string $commentId, string $audioData, string $audioHash, int $bytes): void
    {
        $this->insertRow(TableRegistry::COMMENT_AUDIOS, [
            '_id' => $this->ids->generate(),
            'comment_id' => Guard::objectId($commentId),
            'audioData' => $audioData,
            'audioHash' => $audioHash,
            'bytes' => max(0, $bytes),
            'created_at' => SqlDateTime::fromMilliseconds($this->clock->milliseconds()),
        ]);
    }

    /**
     * A comment's recording; null when it has none.
     *
     * @throws DatabaseError
     */
    public function find(string $commentId): ?AudioRecord
    {
        $table = $this->table(TableRegistry::COMMENT_AUDIOS);
        $wpdb = $this->db;
        $row = $this->oneRow(
            $wpdb->get_row(
                $wpdb->prepare('SELECT * FROM %i WHERE comment_id = %s', $table, Guard::objectId($commentId)),
                ARRAY_A
            ),
            $table
        );

        return null === $row ? null : AudioRecord::fromRow($row);
    }

    /**
     * Deletes a comment's recording; returns whether there was one.
     *
     * @throws DatabaseError
     */
    public function delete(string $commentId): bool
    {
        $table = $this->table(TableRegistry::COMMENT_AUDIOS);
        $wpdb = $this->db;
        $deleted = $wpdb->query(
            $wpdb->prepare('DELETE FROM %i WHERE comment_id = %s', $table, Guard::objectId($commentId))
        );
        $this->failOn($deleted, $table, 'delete from');

        return (int) $deleted > 0;
    }

    /**
     * How many of a member's audio comments wait for approval, for the limit of `AudioSettings::heldLimit()`.
     *
     * @throws DatabaseError
     */
    public function heldOfProfile(string $profileId): int
    {
        $table = $this->table(TableRegistry::COMMENT_AUDIOS);
        $wpdb = $this->db;
        $count = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i AS a INNER JOIN %i AS c ON c._id = a.comment_id
                WHERE c.profile_id = %s AND c.visible = 0 AND c.hidden_by = %s',
                $table,
                $this->table(TableRegistry::COMMENTS),
                Guard::objectId($profileId),
                CommentRecord::HIDDEN_PENDING
            )
        );
        $this->failOn(true, $table, 'read from');

        return (int) $count;
    }

    /**
     * How many recordings the site stores and their decoded size, for the Usage tab.
     *
     * @return array{recordings: int, bytes: int}
     * @throws DatabaseError
     */
    public function totals(): array
    {
        $table = $this->table(TableRegistry::COMMENT_AUDIOS);
        $wpdb = $this->db;
        $row = $this->oneRow(
            $wpdb->get_row(
                $wpdb->prepare('SELECT COUNT(*) AS recordings, COALESCE(SUM(bytes), 0) AS bytes FROM %i', $table),
                ARRAY_A
            ),
            $table
        );

        return [
            'recordings' => (int) ($row['recordings'] ?? 0),
            'bytes' => (int) ($row['bytes'] ?? 0),
        ];
    }

    /**
     * The ids of audio comments waiting for approval (plan specs/audio-comments.md §8.2 M8), oldest first, after the
     * cursor. Only audio comments are held, so the recordings table is the short index of what waits.
     *
     * @param string|null $after The last comment id of the previous page; null for the first page.
     * @return list<string>
     * @throws DatabaseError
     */
    public function pendingCommentIds(?string $after, int $limit): array
    {
        $table = $this->table(TableRegistry::COMMENT_AUDIOS);
        $wpdb = $this->db;
        $rows = $this->allRows(
            $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT c._id AS id FROM %i AS a INNER JOIN %i AS c ON c._id = a.comment_id
                    WHERE c.visible = 0 AND c.hidden_by = %s AND c._id > %s ORDER BY c._id ASC LIMIT %d',
                    $table,
                    $this->table(TableRegistry::COMMENTS),
                    CommentRecord::HIDDEN_PENDING,
                    null === $after ? '' : Guard::objectId($after),
                    max(1, $limit)
                ),
                ARRAY_A
            ),
            $table
        );

        return array_values(array_filter(
            array_map(static fn (array $row): string => is_string($row['id'] ?? null) ? $row['id'] : '', $rows),
            static fn (string $id): bool => '' !== $id
        ));
    }

    /**
     * One page of the recordings of a member's comments, oldest first, for the personal data exporter.
     *
     * @return list<array{record: AudioRecord, post: string}> Each recording with its comment's post.
     * @throws DatabaseError
     */
    public function pageOfProfile(string $profileId, int $offset, int $limit): array
    {
        $table = $this->table(TableRegistry::COMMENT_AUDIOS);
        $wpdb = $this->db;
        $rows = $this->allRows(
            $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT a.*, c.post AS comment_post FROM %i AS a INNER JOIN %i AS c ON c._id = a.comment_id
                    WHERE c.profile_id = %s ORDER BY a.created_at ASC, a._id ASC LIMIT %d OFFSET %d',
                    $table,
                    $this->table(TableRegistry::COMMENTS),
                    Guard::objectId($profileId),
                    max(1, $limit),
                    max(0, $offset)
                ),
                ARRAY_A
            ),
            $table
        );

        return array_map(
            static fn (array $row): array => [
                'record' => AudioRecord::fromRow($row),
                'post' => is_string($row['comment_post'] ?? null) ? $row['comment_post'] : '',
            ],
            $rows
        );
    }
}
// phpcs:enable
