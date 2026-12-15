<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Id\EntityId;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the import links the plugin's own rows, in batches, uncached.

/**
 * Links imported posts to WordPress posts (specs/migration-format.md "Import", step 4). `entity` cannot be inverted,
 * so the posts of the enabled types are walked in id order, each one's `entity` computed (identifiers.md) and given
 * to the Quelora post that has it and no WordPress post yet. A post already linked keeps its link (the entity map of
 * cloud mode keeps most of them current). What is left without one is listed in the report.
 */
final class PostLinker
{
    public function __construct(private wpdb $db, private TableRegistry $tables, private EnabledPostTypes $types)
    {
    }

    /**
     * Links the Quelora posts of up to `$limit` WordPress posts after `$after`.
     *
     * @return array{last: int, linked: int, more: bool}
     * @throws DatabaseError
     */
    public function batch(int $after, int $limit): array
    {
        $types = $this->types->all();
        if ([] === $types) {
            return ['last' => $after, 'linked' => 0, 'more' => false];
        }
        $wpdb = $this->db;
        $ids = $wpdb->get_col($wpdb->prepare(
            'SELECT ID FROM %i WHERE ID > %d AND post_type IN (' . implode(', ', array_fill(0, count($types), '%s'))
            . ") AND post_status NOT IN ('auto-draft', 'inherit') ORDER BY ID LIMIT %d",
            array_merge([$wpdb->posts, $after], $types, [$limit])
        ));
        $this->failOnError();
        $ids = array_map('intval', $ids);
        if ([] === $ids) {
            return ['last' => $after, 'linked' => 0, 'more' => false];
        }
        $table = $this->tables->name(TableRegistry::POSTS);
        // A WordPress post that a Quelora post already points at stays as it is.
        $taken = $wpdb->get_col($wpdb->prepare(
            'SELECT wp_post_id FROM %i WHERE wp_post_id IN (' . implode(', ', array_fill(0, count($ids), '%d')) . ')',
            array_merge([$table], $ids)
        ));
        $this->failOnError();
        $taken = array_flip(array_map('intval', $taken));
        $cases = [];
        $values = [];
        $entities = [];
        foreach ($ids as $id) {
            if (!isset($taken[$id])) {
                $entity = EntityId::fromPostId($id);
                $cases[] = 'WHEN %s THEN %d';
                $values[] = $entity;
                $values[] = $id;
                $entities[] = $entity;
            }
        }
        $linked = 0;
        if ([] !== $entities) {
            $result = $wpdb->query($wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $cases holds placeholders only.
                'UPDATE %i SET wp_post_id = CASE entity ' . implode(' ', $cases) . ' END WHERE wp_post_id IS NULL'
                . ' AND entity IN (' . implode(', ', array_fill(0, count($entities), '%s')) . ')',
                array_merge([$table], $values, $entities)
            ));
            $this->failOnError();
            $linked = is_int($result) ? $result : 0;
        }

        return ['last' => $ids[count($ids) - 1], 'linked' => $linked, 'more' => count($ids) >= $limit];
    }

    /**
     * The Quelora posts with no WordPress post: how many, and the first ones (`_id`, `entity`, `title`, `link`).
     *
     * @return array{count: int, sample: list<array{id: string, entity: string, title: string|null, link: string|null}>}
     * @throws DatabaseError
     */
    public function unlinked(int $sample): array
    {
        $wpdb = $this->db;
        $table = $this->tables->name(TableRegistry::POSTS);
        $count = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE wp_post_id IS NULL', $table));
        $this->failOnError();
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT _id, entity, title, link FROM %i WHERE wp_post_id IS NULL ORDER BY _id LIMIT %d',
                $table,
                $sample
            ),
            ARRAY_A
        );
        $this->failOnError();
        $list = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $list[] = [
                'id' => (string) $row['_id'],
                'entity' => (string) $row['entity'],
                'title' => null === $row['title'] ? null : (string) $row['title'],
                'link' => null === $row['link'] ? null : (string) $row['link'],
            ];
        }

        return ['count' => $count, 'sample' => $list];
    }

    /**
     * @throws DatabaseError
     */
    private function failOnError(): void
    {
        if ('' !== $this->db->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; the job log keeps it.
            throw new DatabaseError('Could not link the imported posts: ' . $this->db->last_error);
        }
    }
}
