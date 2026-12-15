<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Posts;

use Closure;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use WP_Post;

/**
 * The Quelora comment counts of the posts a request shows (task 3.15), for the posts list's "Comments" column and the
 * `get_comments_number` filter.
 *
 * Counts are read in batches, never one query per post: every post of an enabled type that a query returns
 * (`the_posts`) waits in a batch, and the first count asked for loads the whole batch at once, the asked post
 * included. A post no query returned is loaded alone. Each post is read at most once per request.
 *
 * The source depends on the mode: the local tables, or the snapshots of the cloud's threads in cloud mode (decision
 * D139). A database fault counts as "unknown": callers keep WordPress's own value and the page still renders.
 */
final class CommentCounts
{
    /** @var Closure(): bool */
    private Closure $cloud;

    /**
     * What each read post got: its count, or null when the source knows nothing about it.
     *
     * @var array<int, CommentCount|null>
     */
    private array $loaded = [];

    /**
     * The posts waiting for the next batch, as keys.
     *
     * @var array<int, true>
     */
    private array $deferred = [];

    /**
     * @param EnabledPostTypes   $types       The post types that take comments.
     * @param CommentCountSource $local       The counts of the local tables.
     * @param CommentCountSource $cloudCounts The counts of cloud mode.
     * @param Closure(): bool    $cloud       Whether the site is in cloud mode.
     */
    public function __construct(
        private EnabledPostTypes $types,
        private CommentCountSource $local,
        private CommentCountSource $cloudCounts,
        Closure $cloud
    ) {
        $this->cloud = $cloud;
    }

    /**
     * Hooks the batching to the queries of the request.
     */
    public function register(): void
    {
        add_filter('the_posts', [$this, 'onThePosts']);
    }

    /**
     * `the_posts`: queues the posts of enabled types for the next batch. Reads nothing.
     *
     * @param mixed $posts The posts a query found.
     * @return mixed The same posts.
     */
    public function onThePosts(mixed $posts): mixed
    {
        if (!is_array($posts) || [] === $posts) {
            return $posts;
        }
        $enabled = $this->types->all();
        foreach ($posts as $post) {
            if ($post instanceof WP_Post && in_array($post->post_type, $enabled, true)) {
                $this->defer($post->ID);
            }
        }

        return $posts;
    }

    /**
     * Queues a post for the next batch, unless it was read already.
     */
    public function defer(int $postId): void
    {
        if ($postId > 0 && !array_key_exists($postId, $this->loaded)) {
            $this->deferred[$postId] = true;
        }
    }

    /**
     * The post's count, or null when it is unknown (cloud mode without a snapshot, or a database fault).
     */
    public function find(int $postId): ?CommentCount
    {
        if ($postId <= 0) {
            return null;
        }
        if (!array_key_exists($postId, $this->loaded)) {
            $this->deferred[$postId] = true;
            $this->load();
        }

        return $this->loaded[$postId] ?? null;
    }

    /**
     * Whether the counts come from the cloud's snapshots, which cannot be sorted on nor opened in the admin app.
     */
    public function fromCloud(): bool
    {
        return ($this->cloud)();
    }

    /**
     * Reads the waiting batch.
     */
    private function load(): void
    {
        $postIds = array_keys($this->deferred);
        $this->deferred = [];
        try {
            $counts = ($this->fromCloud() ? $this->cloudCounts : $this->local)->counts($postIds);
        } catch (DatabaseError) {
            $counts = [];
        }
        foreach ($postIds as $postId) {
            $this->loaded[$postId] = $counts[$postId] ?? null;
        }
    }
}
