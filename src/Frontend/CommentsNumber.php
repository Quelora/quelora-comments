<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Frontend;

use Closure;
use Quelora\Comments\Domain\Posts\CommentCounts;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use WP_Post;

/**
 * The comment count themes show (`get_comments_number`, task 3.15): Quelora's count for the posts Quelora shows
 * comments on, so "3 comments" under a title matches the thread below it, in local and cloud mode.
 *
 * Quelora shows on a post of an enabled type whose comments are open or that already has Quelora comments
 * (ActivePage); on the others WordPress's own comments template stays, and so does its count. The count is
 * WordPress's own too while the original plugin is active (decision D43) and, in cloud mode, for a post without a
 * snapshot of its thread (CloudCommentCounts). Counts are read in batches (CommentCounts), so a listing of ten posts
 * costs one query, not ten.
 *
 * Themes that read `$post->comment_count` directly, and the site-wide totals of `wp_count_comments()`, are not
 * covered: WordPress offers no filter for the first, and the second counts the comments table.
 */
final class CommentsNumber
{
    /** @var Closure(): bool */
    private Closure $legacyPluginActive;

    /**
     * @param EnabledPostTypes       $types              The post types that take comments.
     * @param CommentCounts          $counts             The Quelora counts of the request's posts.
     * @param (Closure(): bool)|null $legacyPluginActive Whether the original plugin is loaded; detected by default.
     */
    public function __construct(
        private EnabledPostTypes $types,
        private CommentCounts $counts,
        ?Closure $legacyPluginActive = null
    ) {
        $this->legacyPluginActive = $legacyPluginActive
            ?? static fn (): bool => class_exists(ActivePage::LEGACY_PLUGIN_CLASS, false);
    }

    /**
     * Hooks the filter.
     */
    public function register(): void
    {
        add_filter('get_comments_number', [$this, 'onCommentsNumber'], 10, 2);
    }

    /**
     * `get_comments_number`: Quelora's count of the post, or WordPress's own value.
     *
     * @param mixed $count  WordPress's count (a numeric string or an integer).
     * @param mixed $postId The post's id.
     * @return mixed The count.
     */
    public function onCommentsNumber(mixed $count, mixed $postId): mixed
    {
        if (!is_numeric($postId) || (int) $postId <= 0 || ($this->legacyPluginActive)()) {
            return $count;
        }
        $post = get_post((int) $postId);
        if (!$post instanceof WP_Post || !$this->types->isEnabled($post->post_type)) {
            return $count;
        }
        $quelora = $this->counts->find($post->ID);
        if (null === $quelora || (0 === $quelora->count && !comments_open($post))) {
            return $count;
        }

        return $quelora->count;
    }
}
