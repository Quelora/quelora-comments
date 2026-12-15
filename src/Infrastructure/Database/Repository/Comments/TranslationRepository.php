<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Comments;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table; it is the cache.

/**
 * `quelora_comment_translates` (specs/data-model.md §14.6): the translations of a comment, one per language, the
 * original's `Comment.translates[]`. A translation is asked for once per comment and language; later readers get the
 * stored one. The rows are cleared when the comment's text changes or its author deletes it.
 */
final class TranslationRepository extends Repository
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
     * The stored translation of a comment into a language; null when there is none.
     *
     * @throws DatabaseError
     */
    public function find(string $commentId, string $language): ?string
    {
        $table = $this->table(TableRegistry::COMMENT_TRANSLATES);
        $wpdb = $this->db;
        $text = $wpdb->get_var($wpdb->prepare(
            'SELECT text FROM %i WHERE comment_id = %s AND language = %s',
            $table,
            Guard::objectId($commentId),
            $language
        ));
        $this->failOn(true, $table, 'read from');

        return null === $text ? null : (string) $text;
    }

    /**
     * Stores a translation after the comment's others (`translates.push`) and returns the stored text: when another
     * request stored one for the same language meanwhile, that one (`UNIQUE KEY comment_language`).
     *
     * @throws DatabaseError
     */
    public function store(string $commentId, string $language, string $text): string
    {
        $table = $this->table(TableRegistry::COMMENT_TRANSLATES);
        $wpdb = $this->db;
        $next = $wpdb->get_var($wpdb->prepare(
            'SELECT COALESCE(MAX(position) + 1, 0) FROM %i WHERE comment_id = %s',
            $table,
            Guard::objectId($commentId)
        ));
        $this->failOn(true, $table, 'read from');
        try {
            $this->insertRow(TableRegistry::COMMENT_TRANSLATES, [
                '_id' => $this->ids->generate(),
                'comment_id' => $commentId,
                'position' => (int) $next,
                'language' => $language,
                'text' => $text,
                'created_at' => SqlDateTime::fromMilliseconds($this->clock->milliseconds()),
            ]);
        } catch (DuplicateRow) {
            return $this->find($commentId, $language) ?? $text;
        }

        return $text;
    }

    /**
     * Deletes every translation of a comment; returns how many there were.
     *
     * @throws DatabaseError
     */
    public function clear(string $commentId): int
    {
        $table = $this->table(TableRegistry::COMMENT_TRANSLATES);
        $wpdb = $this->db;
        $deleted = $wpdb->query(
            $wpdb->prepare('DELETE FROM %i WHERE comment_id = %s', $table, Guard::objectId($commentId))
        );
        $this->failOn($deleted, $table, 'delete from');

        return (int) $deleted;
    }
}
