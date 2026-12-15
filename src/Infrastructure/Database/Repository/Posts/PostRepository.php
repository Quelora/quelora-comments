<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Posts;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Counters;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\Repository\Row;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table; caching is the domain layer's choice.

/**
 * `quelora_posts`: rows and the statics of the original Post model (specs/data-model.md §3.3).
 *
 * The statics are single-row updates that return the updated row, like Mongoose's `findByIdAndUpdate(..., {new:
 * true})`; they return null when the post does not exist. Creating posts from WordPress posts is the posts domain's
 * job (task 1.6); this class only stores what it is given.
 */
final class PostRepository extends Repository
{
    /**
     * Time between a move to trash and the scheduled purge: exactly 60 days, as the original computes it.
     */
    public const PURGE_DELAY_MS = 5_184_000_000;

    /**
     * @param wpdb          $db       WordPress database access.
     * @param TableRegistry $tables   Table names of the current site.
     * @param Counters      $counters Counter updates.
     * @param Clock         $clock    Time source for stored dates.
     */
    public function __construct(wpdb $db, TableRegistry $tables, private Counters $counters, private Clock $clock)
    {
        parent::__construct($db, $tables);
    }

    /**
     * Stores a new post.
     *
     * @throws DuplicateRow  On `PRIMARY`, `entity` (another request created the post first) or `wp_post_id`.
     * @throws DatabaseError
     */
    public function insert(PostRecord $post): void
    {
        $this->insertRow(TableRegistry::POSTS, [
            '_id' => $post->id,
            'entity' => $post->entity,
            'reference' => $post->reference,
            'title' => $post->title,
            'link' => $post->link,
            'type' => $post->type,
            'description' => $post->description,
            'image' => $post->image,
            'config' => self::jsonObject($post->config),
            'sharesCount' => $post->sharesCount,
            'commentCount' => $post->commentCount,
            'likesCount' => $post->likesCount,
            'viewsCount' => $post->viewsCount,
            'moreCommentsRef' => null === $post->moreCommentsRef ? null : self::json($post->moreCommentsRef),
            'metadata' => null === $post->metadata ? null : self::jsonObject($post->metadata),
            'deletion_status' => $post->deletionStatus,
            'deletion_movedToTrashAt' => $post->deletionMovedToTrashAt,
            'deletion_scheduledPurgeAt' => $post->deletionScheduledPurgeAt,
            'deletion_movedBy' => $post->deletionMovedBy,
            'deletion_movedBy_wp_user_id' => $post->deletionMovedByWpUserId,
            'created_at' => $post->createdAt,
            'updated_at' => $post->updatedAt,
            'wp_post_id' => $post->wpPostId,
        ]);
    }

    /**
     * @throws DatabaseError
     */
    public function findById(string $id): ?PostRecord
    {
        return $this->findBy('_id', Guard::objectId($id));
    }

    /**
     * The post the widget addresses by `entity`, whatever its deletion status.
     *
     * @throws DatabaseError
     */
    public function findByEntity(string $entity): ?PostRecord
    {
        return $this->findBy('entity', Guard::objectId($entity));
    }

    /**
     * The post the widget's reads address: by `entity`, public only (active, decision D9, and its WordPress post
     * published without a password, PostVisibility).
     *
     * @throws DatabaseError
     */
    public function findActiveByEntity(string $entity): ?PostRecord
    {
        $post = $this->findByEntity($entity);

        return null !== $post && PostVisibility::isPublic($post) ? $post : null;
    }

    /**
     * The active posts with these ids, by id; unknown and trashed posts are absent (the posts a profile's activity
     * lists refer to: items of a trashed post stop showing with its comments, decision D9).
     *
     * @param list<string> $ids Queried in chunks of MAX_PAGE.
     * @return array<string, PostRecord>
     * @throws DatabaseError
     */
    public function findActiveByIds(array $ids): array
    {
        $table = $this->table(TableRegistry::POSTS);
        $found = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::MAX_PAGE) as $chunk) {
            $chunk = array_map([Guard::class, 'objectId'], $chunk);
            $wpdb = $this->db;
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE deletion_status = %s AND _id IN ('
                    . implode(', ', array_fill(0, count($chunk), '%s')) . ')',
                    array_merge([$table, PostRecord::STATUS_ACTIVE], $chunk)
                ),
                ARRAY_A
            );
            foreach ($this->allRows($rows, $table) as $row) {
                $post = PostRecord::fromRow($row);
                $found[$post->id] = $post;
            }
        }
        PostVisibility::prime($found);

        // Public only (PostVisibility): items of an unpublished post stop showing, as those of a trashed one.
        return array_filter($found, [PostVisibility::class, 'isPublic']);
    }

    /**
     * The active posts among the entities (`/posts/stats`), in no particular order; unknown entities are absent.
     *
     * @param list<string> $entities At most MAX_PAGE entities.
     * @return list<PostRecord>
     * @throws DatabaseError
     */
    public function findActiveByEntities(array $entities): array
    {
        if ([] === $entities) {
            return [];
        }
        $entities = array_map([Guard::class, 'objectId'], array_slice($entities, 0, self::MAX_PAGE));
        $table = $this->table(TableRegistry::POSTS);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE deletion_status = %s AND entity IN ('
                . implode(', ', array_fill(0, count($entities), '%s')) . ')',
                array_merge([$table, PostRecord::STATUS_ACTIVE], $entities)
            ),
            ARRAY_A
        );
        $posts = array_map(
            static fn (array $row): PostRecord => PostRecord::fromRow($row),
            $this->allRows($rows, $table)
        );
        PostVisibility::prime($posts);

        return array_values(array_filter($posts, [PostVisibility::class, 'isPublic']));
    }

    /**
     * @throws DatabaseError
     */
    public function findByWpPostId(int $wpPostId): ?PostRecord
    {
        $table = $this->table(TableRegistry::POSTS);
        $wpdb = $this->db;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE wp_post_id = %d', $table, $wpPostId), ARRAY_A);
        $row = $this->oneRow($row, $table);

        return null === $row ? null : PostRecord::fromRow($row);
    }

    /**
     * Up to `$limit` posts linked to a WordPress post whose id is above `$afterWpPostId`, in that id's order, whatever
     * their deletion status (the reconcile after cloud mode walks them, decision D157; `wp_post_id` is a unique key).
     *
     * @return list<PostRecord>
     * @throws DatabaseError
     */
    public function linkedAfter(int $afterWpPostId, int $limit): array
    {
        $table = $this->table(TableRegistry::POSTS);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE wp_post_id > %d ORDER BY wp_post_id LIMIT %d',
                $table,
                max(0, $afterWpPostId),
                self::limit($limit)
            ),
            ARRAY_A
        );

        return array_map([PostRecord::class, 'fromRow'], $this->allRows($rows, $table));
    }

    /**
     * Which of the entities already have a post, whatever its deletion status (the backfill skips them).
     *
     * @param list<string> $entities At most MAX_PAGE entities.
     * @return list<string> The stored ones, in no particular order.
     * @throws DatabaseError
     */
    public function existingEntities(array $entities): array
    {
        if ([] === $entities) {
            return [];
        }
        $entities = array_map([Guard::class, 'objectId'], array_slice($entities, 0, self::MAX_PAGE));
        $table = $this->table(TableRegistry::POSTS);
        $wpdb = $this->db;
        $found = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT entity FROM %i WHERE entity IN (' . implode(', ', array_fill(0, count($entities), '%s')) . ')',
                array_merge([$table], $entities)
            )
        );
        $this->failOn(true, $table, 'read from');

        return array_map('strval', $found);
    }

    /**
     * Number of active posts (the status screen compares it with the published posts of the enabled types).
     *
     * @throws DatabaseError
     */
    public function countActive(): int
    {
        $table = $this->table(TableRegistry::POSTS);
        $wpdb = $this->db;
        $count = $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE deletion_status = %s', $table, PostRecord::STATUS_ACTIVE)
        );
        $this->failOn(true, $table, 'read from');

        return (int) $count;
    }

    /**
     * Number of posts of an admin listing (specs/admin-api.md P1).
     *
     * @throws DatabaseError
     */
    public function countListed(PostListing $listing): int
    {
        $table = $this->table(TableRegistry::POSTS);
        $from = $listing->createdFrom ?? '';
        $to = $listing->createdTo ?? '';
        $wpdb = $this->db;
        $count = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM %i WHERE deletion_status = %s
                AND (%s = '' OR created_at >= %s) AND (%s = '' OR created_at <= %s)",
                $table,
                $listing->status,
                $from,
                '' === $from ? SqlDateTime::EARLIEST : $from,
                $to,
                '' === $to ? SqlDateTime::LATEST : $to
            )
        );
        $this->failOn(true, $table, 'read from');

        return (int) $count;
    }

    /**
     * One page of an admin listing, in its order. The direction is chosen in SQL (a `CASE` per direction), so the
     * statement stays a single prepared literal.
     *
     * @param int $offset Rows to skip.
     * @param int $limit  Rows to return, 1..MAX_PAGE.
     * @return list<PostRecord>
     * @throws DatabaseError
     */
    public function listed(PostListing $listing, int $offset, int $limit): array
    {
        $table = $this->table(TableRegistry::POSTS);
        $from = $listing->createdFrom ?? '';
        $to = $listing->createdTo ?? '';
        $ascending = $listing->ascending ? 1 : 0;
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM %i WHERE deletion_status = %s
                AND (%s = '' OR created_at >= %s) AND (%s = '' OR created_at <= %s)
                ORDER BY CASE WHEN %d = 1 THEN %i END ASC, CASE WHEN %d = 0 THEN %i END DESC, _id DESC
                LIMIT %d OFFSET %d",
                $table,
                $listing->status,
                $from,
                '' === $from ? SqlDateTime::EARLIEST : $from,
                $to,
                '' === $to ? SqlDateTime::LATEST : $to,
                $ascending,
                $listing->sortColumn,
                $ascending,
                $listing->sortColumn,
                self::limit($limit),
                max(0, $offset)
            ),
            ARRAY_A
        );

        return array_map(
            static fn (array $row): PostRecord => PostRecord::fromRow($row),
            $this->allRows($rows, $table)
        );
    }

    /**
     * The fields an admin listing's text and configuration filters read (`_id`, `reference`, `title`, `description`
     * and the stored `config` overrides), of every post of the listing, in its order.
     *
     * @return list<array{_id: string, reference: ?string, title: ?string, description: ?string, config: array<mixed>}>
     * @throws DatabaseError
     */
    public function listedFields(PostListing $listing): array
    {
        $table = $this->table(TableRegistry::POSTS);
        $from = $listing->createdFrom ?? '';
        $to = $listing->createdTo ?? '';
        $ascending = $listing->ascending ? 1 : 0;
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT _id, reference, title, description, config FROM %i WHERE deletion_status = %s
                AND (%s = '' OR created_at >= %s) AND (%s = '' OR created_at <= %s)
                ORDER BY CASE WHEN %d = 1 THEN %i END ASC, CASE WHEN %d = 0 THEN %i END DESC, _id DESC",
                $table,
                $listing->status,
                $from,
                '' === $from ? SqlDateTime::EARLIEST : $from,
                $to,
                '' === $to ? SqlDateTime::LATEST : $to,
                $ascending,
                $listing->sortColumn,
                $ascending,
                $listing->sortColumn
            ),
            ARRAY_A
        );

        return array_map(
            static fn (array $row): array => [
                '_id' => Row::string($row, '_id'),
                'reference' => Row::nullableString($row, 'reference'),
                'title' => Row::nullableString($row, 'title'),
                'description' => Row::nullableString($row, 'description'),
                'config' => Row::json($row, 'config') ?? [],
            ],
            $this->allRows($rows, $table)
        );
    }

    /**
     * The posts with these ids, in the order of the ids; unknown ids are left out.
     *
     * @param list<string> $ids At most MAX_PAGE ids.
     * @return list<PostRecord>
     * @throws DatabaseError
     */
    public function findByIds(array $ids): array
    {
        $ids = array_map([Guard::class, 'objectId'], array_slice($ids, 0, self::MAX_PAGE));
        if ([] === $ids) {
            return [];
        }
        $table = $this->table(TableRegistry::POSTS);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE _id IN (' . implode(', ', array_fill(0, count($ids), '%s')) . ')',
                array_merge([$table], $ids)
            ),
            ARRAY_A
        );
        $found = [];
        foreach ($this->allRows($rows, $table) as $row) {
            $post = PostRecord::fromRow($row);
            $found[$post->id] = $post;
        }

        return array_values(array_filter(array_map(
            static fn (string $id): ?PostRecord => $found[$id] ?? null,
            $ids
        )));
    }

    /**
     * Static `addShare`: one more share (logged-in or anonymous).
     *
     * @throws DatabaseError
     */
    public function addShare(string $id): ?PostRecord
    {
        $this->counters->add(TableRegistry::POSTS, 'sharesCount', $id, 1);

        return $this->findById($id);
    }

    /**
     * Static `incrementComment`: a visible comment or reply was added.
     *
     * @throws DatabaseError
     */
    public function incrementComment(string $id): ?PostRecord
    {
        $this->counters->add(TableRegistry::POSTS, 'commentCount', $id, 1);

        return $this->findById($id);
    }

    /**
     * Static `decrementComment`: a comment or reply stopped being visible.
     *
     * @throws DatabaseError
     */
    public function decrementComment(string $id): ?PostRecord
    {
        $this->counters->add(TableRegistry::POSTS, 'commentCount', $id, -1);

        return $this->findById($id);
    }

    /**
     * Static `moveToTrash`. The caller checks that the post is active, as the original controller does;
     * `updated_at` is not touched, as in the original.
     *
     * @param int|null $wpUserId WordPress user who trashed it (local column; the cloud's `movedBy` stays NULL).
     * @throws DatabaseError
     */
    public function moveToTrash(string $id, ?int $wpUserId): ?PostRecord
    {
        $now = $this->clock->milliseconds();
        $table = $this->table(TableRegistry::POSTS);
        $wpdb = $this->db;
        // %d cannot express NULL, so the user id is written as text or as a literal NULL by two statements.
        if (null === $wpUserId) {
            $updated = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE %i SET deletion_status = 'trash', deletion_movedToTrashAt = %s,
                    deletion_scheduledPurgeAt = %s, deletion_movedBy = NULL, deletion_movedBy_wp_user_id = NULL
                    WHERE _id = %s",
                    $table,
                    SqlDateTime::fromMilliseconds($now),
                    SqlDateTime::fromMilliseconds($now + self::PURGE_DELAY_MS),
                    Guard::objectId($id)
                )
            );
        } else {
            $updated = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE %i SET deletion_status = 'trash', deletion_movedToTrashAt = %s,
                    deletion_scheduledPurgeAt = %s, deletion_movedBy = NULL, deletion_movedBy_wp_user_id = %d
                    WHERE _id = %s",
                    $table,
                    SqlDateTime::fromMilliseconds($now),
                    SqlDateTime::fromMilliseconds($now + self::PURGE_DELAY_MS),
                    $wpUserId,
                    Guard::objectId($id)
                )
            );
        }
        $this->failOn($updated, $table, 'trash a post in');

        return $this->findById($id);
    }

    /**
     * Static `restoreFromTrash`. The caller checks that the post is in the trash; `updated_at` is not touched.
     *
     * @throws DatabaseError
     */
    public function restoreFromTrash(string $id): ?PostRecord
    {
        $table = $this->table(TableRegistry::POSTS);
        $wpdb = $this->db;
        $updated = $wpdb->query(
            $wpdb->prepare(
                "UPDATE %i SET deletion_status = 'active', deletion_movedToTrashAt = NULL,
                deletion_scheduledPurgeAt = NULL, deletion_movedBy = NULL, deletion_movedBy_wp_user_id = NULL
                WHERE _id = %s",
                $table,
                Guard::objectId($id)
            )
        );
        $this->failOn($updated, $table, 'restore a post in');

        return $this->findById($id);
    }

    /**
     * The update branch of the original sync (`batchUpsertNodes`, `$set` semantics): title, description, link, type,
     * image and the three `metadata` paths it sets, `updated_at`, and the WordPress link when the row had none.
     * `config`, `reference`, counters and the deletion state are untouched. Returns the updated row.
     *
     * @param PostRecord $post     The stored row (its `metadata` keeps the keys the sync does not set).
     * @param int        $wpPostId The WordPress post the content comes from.
     * @throws DuplicateRow  On `wp_post_id`: another row is linked to that post.
     * @throws DatabaseError
     */
    public function updateContent(PostRecord $post, PostContent $content, int $wpPostId): ?PostRecord
    {
        $values = [
            'title' => $content->title,
            'description' => $content->description,
            'link' => $content->link,
            'type' => $content->type,
            'image' => $content->image,
            'metadata' => self::jsonObject(array_merge($post->metadata ?? [], $content->metadata())),
            'updated_at' => SqlDateTime::fromMilliseconds($this->clock->milliseconds()),
        ];
        if (null === $post->wpPostId) {
            $values['wp_post_id'] = $wpPostId;
        }
        $this->updateRow(TableRegistry::POSTS, $post->id, $values);

        return $this->findById($post->id);
    }

    /**
     * The update branch of the admin post form (`PUT /client/upsert-post`, specs/admin-api.md P3): the post's
     * configuration overrides, the text fields the form may change and `updated_at`. Counters, the deletion state
     * and the WordPress link are untouched. Returns the updated row.
     *
     * @param array<mixed>               $config The overrides to store (decision D71).
     * @param array<string, string|null> $fields Values of `reference`, `title`, `link`, `type`, `description`,
     *                                           `image`; other keys are ignored.
     * @throws DatabaseError
     */
    public function updateFromForm(string $id, array $config, array $fields): ?PostRecord
    {
        $values = array_intersect_key(
            $fields,
            array_flip(['reference', 'title', 'link', 'type', 'description', 'image'])
        );
        $values['config'] = self::jsonObject($config);
        $values['updated_at'] = SqlDateTime::fromMilliseconds($this->clock->milliseconds());
        $this->updateRow(TableRegistry::POSTS, Guard::objectId($id), $values);

        return $this->findById($id);
    }

    /**
     * Drops the link to a WordPress post that no longer exists (the row stays, decision D9).
     *
     * @throws DatabaseError
     */
    public function unlinkWpPost(string $id): ?PostRecord
    {
        $this->updateRow(TableRegistry::POSTS, $id, ['wp_post_id' => null]);

        return $this->findById($id);
    }

    /**
     * @param string $column `_id` or `entity` (never input).
     * @throws DatabaseError
     */
    private function findBy(string $column, string $value): ?PostRecord
    {
        $table = $this->table(TableRegistry::POSTS);
        $wpdb = $this->db;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE %i = %s', $table, $column, $value), ARRAY_A);
        $row = $this->oneRow($row, $table);

        return null === $row ? null : PostRecord::fromRow($row);
    }
}
// phpcs:enable
