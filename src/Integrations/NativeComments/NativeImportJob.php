<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\NativeComments;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;

/**
 * The `comments-import` job (stage 4.8): imports native WordPress comments in batches until the run's time budget is
 * spent, then queues its own continuation after the last comment it read, as the posts backfill does.
 *
 * A failed batch throws: the runner retries the job with backoff from the same cursor, and the comments the batch
 * committed before failing are not read again (the import map holds them). Starting it again from the beginning is
 * harmless for the same reason.
 */
final class NativeImportJob implements JobHandler
{
    public const TYPE = 'comments-import';

    /**
     * @param NativeCommentImporter $importer The importer.
     * @param JobQueue              $queue    Receives the continuation.
     * @param int                   $batch    Native comments per batch.
     */
    public function __construct(
        private NativeCommentImporter $importer,
        private JobQueue $queue,
        private int $batch = NativeCommentImporter::BATCH
    ) {
    }

    /**
     * The payload of an import that starts at the beginning, or continues after a native comment id.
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
     * @throws DuplicateRow
     */
    public function handle(array $payload, Deadline $deadline): void
    {
        $after = is_int($payload['after'] ?? null) ? max(0, $payload['after']) : 0;
        do {
            $batch = $this->importer->batch($after, $this->batch);
            $after = $batch->lastId;
        } while ($batch->more && !$deadline->passed());

        if ($batch->more) {
            // Not enqueueOnce(): this job is still running, so it counts as an open job of the type.
            $this->queue->enqueue(self::TYPE, self::payload($after));
        }
    }
}
