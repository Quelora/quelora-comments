<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Sync;

use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Domain\Posts\PublishedPostIds;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\RetryLater;

/**
 * `cloud-backfill` (specs/cloud-mode.md §6.4): sends every published post of the enabled types, then every user of
 * the site, in batches of 50 (nodes and profiles batch-upsert), when the site switches to cloud mode, when a post type
 * is enabled in cloud mode (its posts only) and when an administrator runs it from the jobs screen.
 *
 * Payload: `{"phase": "posts"|"users", "after": <id>, "types": [<post type>, ...]|null, "users": bool}`. Posts and
 * users are walked in id order from `after`; when the runner's budget is spent the job queues its continuation with
 * the last id it reached, as the posts backfill does (PostBackfillJob). A failed batch fails the job, which the queue
 * retries from its payload: the batches sent before are sent again, which the cloud's upserts allow.
 */
final class CloudBackfillJob implements JobHandler
{
    /** The job type. */
    public const TYPE = 'cloud-backfill';

    public const POSTS = 'posts';

    public const USERS = 'users';

    /**
     * @param CloudSyncGate    $gate      Cloud mode, pause and retries.
     * @param PublishedPostIds $published Walks the published posts.
     * @param CloudPostItems   $posts     The posts' items.
     * @param SiteUserIds      $users     Walks the site's users.
     * @param CloudProfiles    $profiles  Sends the users.
     * @param JobQueue         $queue     Receives the continuation.
     * @param int              $batch     Posts or users per call.
     */
    public function __construct(
        private CloudSyncGate $gate,
        private PublishedPostIds $published,
        private CloudPostItems $posts,
        private SiteUserIds $users,
        private CloudProfiles $profiles,
        private JobQueue $queue,
        private int $batch = CloudSyncJobs::BATCH
    ) {
    }

    /**
     * The payload of a backfill.
     *
     * @param string            $phase      POSTS or USERS.
     * @param int               $after      The last id already sent.
     * @param list<string>|null $types      Only the posts of these types; null for every enabled type.
     * @param bool              $withUsers  Whether the users follow the posts.
     * @return array{phase: string, after: int, types: list<string>|null, users: bool}
     */
    public static function payload(
        string $phase = self::POSTS,
        int $after = 0,
        ?array $types = null,
        bool $withUsers = true
    ): array {
        return [
            'phase' => self::USERS === $phase ? self::USERS : self::POSTS,
            'after' => max(0, $after),
            'types' => $types,
            'users' => $withUsers,
        ];
    }

    /**
     * {@inheritDoc}
     *
     * @throws CloudFailure  When the cloud did not accept a batch; the queue retries.
     * @throws RetryLater    When the cloud asked to wait.
     * @throws DatabaseError
     */
    public function handle(array $payload, Deadline $deadline): void
    {
        $phase = self::USERS === ($payload['phase'] ?? null) ? self::USERS : self::POSTS;
        $after = is_int($payload['after'] ?? null) ? max(0, $payload['after']) : 0;
        $types = $payload['types'] ?? null;
        $types = is_array($types) ? array_values(array_filter($types, 'is_string')) : null;
        $withUsers = false !== ($payload['users'] ?? true);

        $this->gate->run(function (CloudSyncApi $api) use ($phase, $after, $types, $withUsers, $deadline): void {
            if (self::POSTS === $phase) {
                $after = $this->sendPosts($api, $after, $types, $deadline);
                if (null !== $after) {
                    $this->queue->enqueue(self::TYPE, self::payload(self::POSTS, $after, $types, $withUsers));
                    return;
                }
                if (!$withUsers) {
                    return;
                }
                $after = 0;
            }
            $after = $this->sendUsers($api, $after, $deadline);
            if (null !== $after) {
                $this->queue->enqueue(self::TYPE, self::payload(self::USERS, $after, $types, $withUsers));
            }
        });
    }

    /**
     * Sends the posts after an id; returns the id to continue after, or null when every post was sent.
     *
     * @param list<string>|null $types
     * @throws CloudFailure
     * @throws DatabaseError
     */
    private function sendPosts(CloudSyncApi $api, int $after, ?array $types, Deadline $deadline): ?int
    {
        do {
            $ids = $this->published->after($after, $types ?? $this->postTypes(), $this->batch);
            $this->posts->send($api, $this->posts->load($ids, $types));
            if ([] !== $ids) {
                $after = $ids[count($ids) - 1];
            }
            $more = count($ids) >= $this->batch;
        } while ($more && !$deadline->passed());

        return $more ? $after : null;
    }

    /**
     * Sends the users after an id; returns the id to continue after, or null when every user was sent.
     *
     * @throws CloudFailure
     * @throws DatabaseError
     */
    private function sendUsers(CloudSyncApi $api, int $after, Deadline $deadline): ?int
    {
        do {
            $ids = $this->users->after($after, $this->batch);
            $this->profiles->send($api, $ids);
            if ([] !== $ids) {
                $after = $ids[count($ids) - 1];
            }
            $more = count($ids) >= $this->batch;
        } while ($more && !$deadline->passed());

        return $more ? $after : null;
    }

    /**
     * Every enabled post type (the items filter them again, so a type disabled meanwhile is skipped).
     *
     * @return list<string>
     */
    private function postTypes(): array
    {
        return $this->posts->enabledTypes();
    }
}
