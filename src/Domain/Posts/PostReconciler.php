<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Posts;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a batch read of post statuses for a background job; uncached.

/**
 * Brings the Quelora posts back in step with WordPress posts that went to WordPress's trash or were deleted while the
 * local `trashed_post` and `deleted_post` handlers were not registered (cloud mode, specs/cloud-mode.md §6.1; decision
 * D157). It applies the rules those handlers apply (PostSync, decision D9) to every Quelora post linked to a WordPress
 * post: a WordPress post in the trash → trash() (an active post goes to the trash); one that no longer exists →
 * delete() (the trash, then the link goes). Nothing is purged, and a post restored in WordPress later is restored by
 * the local `untrashed_post` handler as usual.
 *
 * The posts are walked by `wp_post_id` (a unique key) in batches, so a large site is covered over several runs from a
 * stored cursor. Running it again changes nothing: a trashed post stays as it is, and an unlinked one is no longer
 * walked.
 */
final class PostReconciler
{
    /** WordPress's status of a post in its trash. */
    private const WP_TRASH = 'trash';

    /**
     * @param wpdb           $db    WordPress database access (the WordPress posts' statuses).
     * @param PostRepository $posts Quelora posts.
     * @param PostSync       $sync  The rules of the local handlers.
     */
    public function __construct(private wpdb $db, private PostRepository $posts, private PostSync $sync)
    {
    }

    /**
     * Reconciles the Quelora posts of up to `$limit` WordPress post ids above `$after`.
     *
     * @return array{last: int, checked: int, trashed: int, unlinked: int, more: bool} `last` the cursor to continue
     *         after, `checked` the posts read, `trashed` those moved to the trash, `unlinked` those whose WordPress
     *         post no longer exists.
     * @throws DatabaseError
     */
    public function batch(int $after, int $limit): array
    {
        $linked = $this->posts->linkedAfter($after, $limit);
        $result = ['last' => $after, 'checked' => count($linked), 'trashed' => 0, 'unlinked' => 0, 'more' => false];
        if ([] === $linked) {
            return $result;
        }
        $statuses = $this->statuses(array_map(static fn (PostRecord $post): int => (int) $post->wpPostId, $linked));
        foreach ($linked as $post) {
            $wpPostId = (int) $post->wpPostId;
            $status = $statuses[$wpPostId] ?? null;
            $active = PostRecord::STATUS_ACTIVE === $post->deletionStatus;
            if (null === $status) {
                $this->sync->delete($post, null);
                $result['trashed'] += $active ? 1 : 0;
                ++$result['unlinked'];
            } elseif (self::WP_TRASH === $status && $active) {
                $this->sync->trash($post, null);
                ++$result['trashed'];
            }
            $result['last'] = $wpPostId;
        }
        $result['more'] = count($linked) >= $limit;

        return $result;
    }

    /**
     * The WordPress status of each post id that still exists.
     *
     * @param list<int> $ids
     * @return array<int, string>
     * @throws DatabaseError
     */
    private function statuses(array $ids): array
    {
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT ID, post_status FROM %i WHERE ID IN (' . implode(', ', array_fill(0, count($ids), '%d')) . ')',
                array_merge([$wpdb->posts], $ids)
            ),
            ARRAY_A
        );
        if ('' !== $wpdb->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; the job log keeps it.
            throw new DatabaseError('Could not read the WordPress posts: ' . $wpdb->last_error);
        }
        $statuses = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $statuses[(int) $row['ID']] = (string) $row['post_status'];
        }

        return $statuses;
    }
}
