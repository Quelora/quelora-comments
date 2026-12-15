<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles;

use Quelora\Comments\Domain\Privacy\ErasureStep;
use Quelora\Comments\Domain\Privacy\RelationErasure;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Id\ObjectId;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;

/**
 * The removal of a deleted account's relations (decision D107): its likes, bookmarks, shares, blocks both ways,
 * follows both ways, follow requests sent or received, filed report entries and activities, through the same
 * RelationErasure the personal-data eraser uses, so the other members' counters follow the rows. Comments stay, with
 * the author anonymized (decision D87). The enabled extensions' data of the profile follows the relations
 * (PersonalDataHandler::erase(), specs/gamification.md §11.4).
 *
 * `deleted_user` runs one batch in the request (start()), which is all a typical account has; an account with more
 * hands the rest to the `profile-relations-erase` job, which runs batches until the runner's budget is spent and
 * queues its own continuation while rows remain. Each batch reads what is left, so a run repeated after a failure
 * resumes, and a run for a profile that is gone or already clean does nothing.
 */
final class ProfileRelationsEraseJob implements JobHandler
{
    public const TYPE = 'profile-relations-erase';

    /**
     * Rows per batch: the personal-data eraser's page size. Each row is a short transaction with its counters, so a
     * batch stays well inside an admin request.
     */
    public const BATCH = 100;

    /**
     * @param ProfileRepository $profiles  Finds the profile again when the job runs.
     * @param RelationErasure   $relations Removes a batch of relations with their counters.
     * @param JobQueue          $queue     Receives the remainder and the continuations.
     * @param int               $batch     Rows per batch.
     * @param ErasureStep|null  $extensions The enabled extensions' data of the profile (ExtensionErasure), removed
     *                                      after the relations; null for none.
     */
    public function __construct(
        private ProfileRepository $profiles,
        private RelationErasure $relations,
        private JobQueue $queue,
        private int $batch = self::BATCH,
        private ?ErasureStep $extensions = null
    ) {
    }

    /**
     * The payload of the job for a profile: its id only, as the queue stores payloads in plain text.
     *
     * @return array{profile: string}
     */
    public static function payload(string $profileId): array
    {
        return ['profile' => $profileId];
    }

    /**
     * The profile id of a payload, or null when it holds none (a malformed row, which no retry would fix).
     *
     * @param array<mixed> $payload
     */
    public static function profileId(array $payload): ?string
    {
        $id = $payload['profile'] ?? null;

        return is_string($id) && ObjectId::isValid($id) ? $id : null;
    }

    /**
     * Removes the first batch of a just-deleted profile's relations and queues the job when rows may remain. A batch
     * that fails part-way is queued too, so the queue's retries finish it; the failure is still thrown for the
     * caller to report.
     *
     * @throws DatabaseError
     * @throws UnknownJobType When the job type is not registered.
     */
    public function start(ProfileRecord $profile): void
    {
        $done = false;
        try {
            $done = !$this->eraseBatch($profile);
        } finally {
            if (!$done) {
                $this->queue->enqueue(self::TYPE, self::payload($profile->id));
            }
        }
    }

    /**
     * {@inheritDoc}
     *
     * @throws DatabaseError
     */
    public function handle(array $payload, Deadline $deadline): void
    {
        $profileId = self::profileId($payload);
        $profile = null === $profileId ? null : $this->profiles->findById($profileId);
        // Only a deleted profile is cleaned: the relations of a live member are theirs to keep.
        if (null === $profile || !$profile->isDeleted) {
            return;
        }

        do {
            $more = $this->eraseBatch($profile);
        } while ($more && !$deadline->passed());

        if ($more) {
            // Not enqueueOnce(): this job is still running, and other deleted accounts may have jobs of the type.
            $this->queue->enqueue(self::TYPE, self::payload($profile->id));
        }
    }

    /**
     * One batch: the relations first, then the extensions' data with what is left of the batch. Returns whether rows
     * may remain.
     *
     * @throws DatabaseError
     */
    private function eraseBatch(ProfileRecord $profile): bool
    {
        $handled = $this->relations->erase($profile, $this->batch);
        if ($handled >= $this->batch) {
            return true;
        }
        if (null === $this->extensions) {
            return false;
        }
        $left = $this->batch - $handled;

        return $this->extensions->erase($profile, $left) >= $left;
    }
}
