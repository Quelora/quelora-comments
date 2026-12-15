<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Posts;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;

/**
 * The `posts-backfill` job (decision D73): creates the Quelora post of every published post of an enabled type that
 * has none, so reads find every commentable post by its indexed `entity` and never fall back to a table scan.
 *
 * Posts are walked in id order, in batches. When the run's time budget is spent the job queues its own
 * continuation with the last id it reached, so a large site is covered over several runs without one run exceeding
 * the budget. Running it again is harmless: posts that have a row are skipped, and a row another request created in
 * the meantime is reused (PostProvisioner).
 */
final class PostBackfillJob implements JobHandler
{
    public const TYPE = 'posts-backfill';

    /**
     * Posts per batch: one id query, one existence query and one primed get_posts() per batch.
     */
    public const BATCH = 100;

    /**
     * @param PublishedPostIds $published Walks the published posts.
     * @param WordPressPosts   $wordPress Loads them.
     * @param PostRepository   $posts     Tells which already have a row.
     * @param PostProvisioner  $creator   Creates the missing rows.
     * @param EnabledPostTypes $types     Post types that take comments, read again for each batch.
     * @param JobQueue         $queue     Receives the continuation.
     * @param int              $batch     Posts per batch.
     */
    public function __construct(
        private PublishedPostIds $published,
        private WordPressPosts $wordPress,
        private PostRepository $posts,
        private PostProvisioner $creator,
        private EnabledPostTypes $types,
        private JobQueue $queue,
        private int $batch = self::BATCH
    ) {
    }

    /**
     * The payload of a backfill that starts at the beginning, or continues after a post id.
     *
     * @return array{after: int}
     */
    public static function payload(int $afterId = 0): array
    {
        return ['after' => max(0, $afterId)];
    }

    /**
     * {@inheritDoc}
     *
     * @throws DatabaseError
     */
    public function handle(array $payload, Deadline $deadline): void
    {
        $after = is_int($payload['after'] ?? null) ? max(0, $payload['after']) : 0;
        do {
            $types = $this->types->all();
            $ids = $this->published->after($after, $types, $this->batch);
            $this->createMissing($ids, $types);
            if ([] !== $ids) {
                $after = $ids[count($ids) - 1];
            }
            $more = count($ids) >= $this->batch;
        } while ($more && !$deadline->passed());

        if ($more) {
            // Not enqueueOnce(): this job is still running, so it counts as an open job of the type.
            $this->queue->enqueue(self::TYPE, self::payload($after));
        }
    }

    /**
     * Creates the rows the posts of one batch lack.
     *
     * @param list<int>    $ids
     * @param list<string> $types
     * @throws DatabaseError
     */
    private function createMissing(array $ids, array $types): void
    {
        $entities = [];
        foreach ($ids as $id) {
            $entities[EntityId::fromPostId($id)] = $id;
        }
        $stored = array_flip($this->posts->existingEntities(array_keys($entities)));
        $missing = array_values(array_diff_key($entities, $stored));
        foreach ($this->wordPress->findMany($missing, $types) as $wpPost) {
            $this->creator->ensureForWpPost($wpPost);
        }
    }
}
