<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Seo;

use Quelora\Comments\Infrastructure\Cache\Transients;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * The snapshots of the cloud's public threads that the no-JavaScript list shows in cloud mode (specs/cloud-mode.md
 * §6.2, decisions D105, D110): one transient per post,
 *
 * `{"cid", "fetchedAt": <unix time>|null, "queuedAt": <unix time>|null, "total": n,
 *   "comments": [{"name", "text", "timestamp"}, …]}`
 *
 * kept for a day (MAX_AGE): in the persistent object cache when the site has one, otherwise in the options table,
 * where WordPress deletes expired rows every day. A snapshot is fresh for an hour (FRESH); after that a page view
 * still shows it and queues one `cloud-seo-refresh`, at most once in REQUEUE seconds per post.
 *
 * Every name carries a generation (`quelora_comments_cloud_seo_generation`, eight hex characters, autoloaded so a
 * page view reads it without a query): a new generation forgets every snapshot at once, as an erasure of personal
 * data in the cloud requires (the snapshots hold members' names and comments). The old transients expire on their
 * own.
 */
final class CloudThreadSnapshots
{
    /** Seconds a snapshot is fresh: after that a page view queues its refresh. */
    public const FRESH = 3600;

    /** Seconds a snapshot is shown at most, refreshed or not. */
    public const MAX_AGE = 86400;

    /** Seconds before a page view queues the refresh of the same post again. */
    public const REQUEUE = 600;

    /** The transients' name prefix, followed by the generation and the post id. */
    public const PREFIX = 'quelora_comments_seo_';

    /**
     * @param Transients  $transients Where the snapshots live.
     * @param OptionStore $options    Holds the generation.
     */
    public function __construct(private Transients $transients, private OptionStore $options)
    {
    }

    /**
     * The post's snapshot for this `cid`, or null when there is none (never fetched, expired, forgotten, or taken for
     * another `cid`).
     *
     * @return array{cid: string, fetchedAt: int|null, queuedAt: int|null, total: int,
     *               comments: list<array{name: string, text: string, timestamp: string}>}|null
     */
    public function find(int $postId, string $cid): ?array
    {
        $generation = $this->generation();
        if ('' === $generation || $postId <= 0) {
            return null;
        }
        $stored = $this->transients->get(self::name($generation, $postId));
        if (!is_array($stored) || ($stored['cid'] ?? null) !== $cid) {
            return null;
        }

        return [
            'cid' => $cid,
            'fetchedAt' => is_int($stored['fetchedAt'] ?? null) ? $stored['fetchedAt'] : null,
            'queuedAt' => is_int($stored['queuedAt'] ?? null) ? $stored['queuedAt'] : null,
            'total' => is_int($stored['total'] ?? null) ? max(0, $stored['total']) : 0,
            'comments' => self::comments($stored['comments'] ?? null),
        ];
    }

    /**
     * Loads the snapshots of many posts at once, before find() reads them one by one (the posts list's counts).
     *
     * @param list<int> $postIds
     */
    public function prime(array $postIds): void
    {
        $generation = $this->generation();
        if ('' === $generation) {
            return;
        }
        $names = [];
        foreach ($postIds as $postId) {
            if ($postId > 0) {
                $names[] = self::name($generation, $postId);
            }
        }
        $this->transients->prime($names);
    }

    /**
     * Stores what the cloud answered for the post.
     *
     * @param list<array{name: string, text: string, timestamp: string}> $comments
     */
    public function save(int $postId, string $cid, int $total, array $comments, int $now): void
    {
        if ($postId <= 0) {
            return;
        }
        $this->transients->set(self::name($this->ensureGeneration(), $postId), [
            'cid' => $cid,
            'fetchedAt' => $now,
            'queuedAt' => null,
            'total' => max(0, $total),
            'comments' => $comments,
        ], self::MAX_AGE);
    }

    /**
     * Records that a refresh of the post was queued, keeping what the snapshot holds.
     */
    public function queued(int $postId, string $cid, int $now): void
    {
        if ($postId <= 0) {
            return;
        }
        $current = $this->find($postId, $cid);
        $this->transients->set(self::name($this->ensureGeneration(), $postId), [
            'cid' => $cid,
            'fetchedAt' => $current['fetchedAt'] ?? null,
            'queuedAt' => $now,
            'total' => $current['total'] ?? 0,
            'comments' => $current['comments'] ?? [],
        ], self::MAX_AGE);
    }

    /**
     * Forgets every snapshot.
     */
    public function forgetAll(): void
    {
        $this->options->set(OptionNames::CLOUD_SEO_GENERATION, bin2hex(random_bytes(4)), true);
    }

    /**
     * The transient of a post.
     */
    private static function name(string $generation, int $postId): string
    {
        return self::PREFIX . $generation . '_' . $postId;
    }

    /**
     * The current generation, '' before the first snapshot.
     */
    private function generation(): string
    {
        $value = $this->options->get(OptionNames::CLOUD_SEO_GENERATION);

        return is_string($value) && 1 === preg_match('/^[0-9a-f]{8}$/D', $value) ? $value : '';
    }

    /**
     * The current generation, created when missing.
     */
    private function ensureGeneration(): string
    {
        $generation = $this->generation();
        if ('' === $generation) {
            $this->forgetAll();
            $generation = $this->generation();
        }

        return $generation;
    }

    /**
     * The stored comments, each with its three strings.
     *
     * @return list<array{name: string, text: string, timestamp: string}>
     */
    private static function comments(mixed $stored): array
    {
        $comments = [];
        foreach (is_array($stored) ? $stored : [] as $comment) {
            if (is_array($comment)) {
                $comments[] = [
                    'name' => is_string($comment['name'] ?? null) ? $comment['name'] : '',
                    'text' => is_string($comment['text'] ?? null) ? $comment['text'] : '',
                    'timestamp' => is_string($comment['timestamp'] ?? null) ? $comment['timestamp'] : '',
                ];
            }
        }

        return $comments;
    }
}
