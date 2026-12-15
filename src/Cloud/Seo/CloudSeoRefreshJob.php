<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Seo;

use Closure;
use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Cloud\Sync\CloudPostVisibility;
use Quelora\Comments\Cloud\Sync\CloudSyncApi;
use Quelora\Comments\Cloud\Sync\CloudSyncGate;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Infrastructure\Http\KeysetPage;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\RetryLater;
use WP_Post;

/**
 * `cloud-seo-refresh` (specs/cloud-mode.md §6.2, §6.4, decision D110): reads the first page of a post's public thread
 * in the cloud, newest first, as a guest does (`GET /posts/{entity}/thread?sort=newest`, anonymous, `X-Client-Id`),
 * and stores what the no-JavaScript list shows (CloudThreadSnapshots): the comment total and, for each visible comment,
 * the author's public name, the text and the date. Payload: `{"post": <post id>}`.
 *
 * Queued by a page view whose snapshot is missing or older than an hour (CloudRecentComments). The cloud gets
 * TIMEOUT seconds: a slow cloud fails the attempt, and the queue tries again later. A post the cloud does not serve
 * (a 404), or that is no longer public here, gets an empty snapshot, so its pages stop queueing for a while. A
 * suspended tenant (`tenant_suspended`, decision D150) keeps the snapshot it has and ends the job. Outside cloud mode
 * the job does nothing (CloudSyncGate).
 */
final class CloudSeoRefreshJob implements JobHandler
{
    /** The job type. */
    public const TYPE = 'cloud-seo-refresh';

    /** Attempts: a refresh that keeps failing is queued again by a later page view. */
    public const MAX_ATTEMPTS = 3;

    /** Seconds the cloud gets to answer (the 1.5 s budget of the plan, spent by the queue instead of a page view). */
    public const TIMEOUT = 1.5;

    /** @var Closure(): int */
    private Closure $clock;

    /**
     * @param CloudSyncGate        $gate      Cloud mode, pause and retries.
     * @param CloudThreadSnapshots $snapshots Stores the snapshot.
     * @param EnabledPostTypes     $types     The post types that take comments.
     * @param Closure(): int       $clock     Current Unix time in seconds.
     */
    public function __construct(
        private CloudSyncGate $gate,
        private CloudThreadSnapshots $snapshots,
        private EnabledPostTypes $types,
        Closure $clock
    ) {
        $this->clock = $clock;
    }

    /**
     * The payload of a post's refresh.
     *
     * @return array{post: int}
     */
    public static function payload(int $postId): array
    {
        return ['post' => $postId];
    }

    /**
     * {@inheritDoc}
     *
     * @throws CloudFailure When the cloud did not answer; the queue retries.
     * @throws RetryLater   When the cloud asked to wait.
     */
    public function handle(array $payload, Deadline $deadline): void
    {
        $postId = is_int($payload['post'] ?? null) ? $payload['post'] : 0;
        if ($postId <= 0 || !$this->gate->open()) {
            return;
        }
        $post = get_post($postId);
        $public = $post instanceof WP_Post && CloudPostVisibility::isPublic($post)
            && $this->types->isEnabled($post->post_type);
        try {
            $this->gate->run(function (CloudSyncApi $api) use ($postId, $public): void {
                $body = $public ? $api->thread(EntityId::fromPostId($postId), self::TIMEOUT) : null;
                [$total, $comments] = self::read($body ?? []);
                $this->snapshots->save($postId, $api->cid(), $total, $comments, ($this->clock)());
            }, false);
        } catch (RetryLater $wait) {
            $cause = $wait->getPrevious();
            if ($cause instanceof CloudFailure && CloudFailure::SUSPENDED === $cause->kind) {
                // A suspended tenant (D150): the snapshot is kept as it is, and a later page view queues the read
                // again (REQUEUE), which also learns when the tenant is active again. No attempt is left to fail.
                return;
            }
            throw $wait;
        }
    }

    /**
     * The total and the visible comments of a thread body, in its order, at most one page.
     *
     * @param array<mixed> $body The cloud's `/thread` body.
     * @return array{0: int, 1: list<array{name: string, text: string, timestamp: string}>}
     */
    private static function read(array $body): array
    {
        $thread = is_array($body['comments'] ?? null) ? $body['comments'] : [];
        $total = is_int($thread['total'] ?? null) ? max(0, $thread['total']) : 0;
        $comments = [];
        foreach (is_array($thread['list'] ?? null) ? $thread['list'] : [] as $comment) {
            if (!is_array($comment) || true !== ($comment['visible'] ?? null)) {
                continue;
            }
            $profile = is_array($comment['profile'] ?? null) ? $comment['profile'] : [];
            $comments[] = [
                'name' => is_string($profile['name'] ?? null) ? $profile['name'] : '',
                'text' => is_string($comment['text'] ?? null) ? $comment['text'] : '',
                'timestamp' => is_string($comment['timestamp'] ?? null) ? $comment['timestamp'] : '',
            ];
            if (count($comments) >= KeysetPage::SIZE) {
                break;
            }
        }

        return [$total, $comments];
    }
}
