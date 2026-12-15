<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Sync;

use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Cloud\Seo\CloudThreadSnapshots;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\RetryLater;

/**
 * `cloud-profile-erase` (specs/cloud-mode.md §6.1, §6.4, C6): erases a deleted account's cloud profile in `anonymize`
 * mode (decision D87: the comments keep their text under an anonymized profile; D107: the relations go). Payload:
 * `{"author": "<64 hex>", "mode": "anonymize", "page": 1}`.
 *
 * Queued by `deleted_user` in cloud mode (CloudSyncHooks), in place of the local erasure. Pages are erased until the
 * cloud answers `done` or the runner's budget is spent; the rest goes to a continuation with the next page. The job
 * is retried until it succeeds (CloudSyncJobs::ERASE_MAX_ATTEMPTS): an account deleted in WordPress must not stay
 * readable in the cloud. The erase route is cloud item C6, a gap today: the cloud answers 404 and the job waits. Once
 * the erasure is complete the SEO snapshots are forgotten (CloudThreadSnapshots), since they may show the profile's
 * name.
 */
final class CloudProfileEraseJob implements JobHandler
{
    /** The job type. */
    public const TYPE = 'cloud-profile-erase';

    /** The mode of a deleted account (D87). */
    public const ANONYMIZE = 'anonymize';

    /** The mode of a personal data erasure (D85). */
    public const ERASE = 'erase';

    /**
     * @param CloudSyncGate        $gate      Cloud mode, pause and retries.
     * @param JobQueue             $queue     Receives the continuation.
     * @param CloudThreadSnapshots $snapshots Forgotten once the erasure is complete: they may show the profile.
     */
    public function __construct(
        private CloudSyncGate $gate,
        private JobQueue $queue,
        private CloudThreadSnapshots $snapshots
    ) {
    }

    /**
     * The payload of an erasure, from a page.
     *
     * @return array{author: string, mode: string, page: int}
     */
    public static function payload(string $author, string $mode = self::ANONYMIZE, int $page = 1): array
    {
        return ['author' => $author, 'mode' => $mode, 'page' => max(1, $page)];
    }

    /**
     * {@inheritDoc}
     *
     * @throws CloudFailure  When the cloud did not accept a page; the queue retries from that page.
     * @throws RetryLater    When the cloud asked to wait.
     * @throws DatabaseError When the continuation cannot be queued.
     */
    public function handle(array $payload, Deadline $deadline): void
    {
        $author = $payload['author'] ?? null;
        $mode = $payload['mode'] ?? self::ANONYMIZE;
        if (!is_string($author) || 1 !== preg_match('/^[0-9a-f]{64}$/D', $author)) {
            return;
        }
        $mode = self::ERASE === $mode ? self::ERASE : self::ANONYMIZE;
        $page = is_int($payload['page'] ?? null) ? max(1, $payload['page']) : 1;
        $this->gate->run(function (CloudSyncApi $api) use ($author, $mode, $page, $deadline): void {
            while (!$api->eraseProfile($author, $mode, $page)) {
                ++$page;
                if ($deadline->passed()) {
                    $this->queue->enqueue(self::TYPE, self::payload($author, $mode, $page));
                    return;
                }
            }
            $this->snapshots->forgetAll();
        }, false);
    }
}
