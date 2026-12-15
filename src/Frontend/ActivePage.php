<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Frontend;

use Closure;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Id\EntityId;
use WP_Post;

/**
 * Decides whether the current front-end request shows Quelora, and for which posts.
 *
 * Quelora runs on the singular view of a published post of an enabled type (decision D40) whose comments are open,
 * or that already has Quelora comments, so closing comments on an old post keeps its discussion readable (the API
 * then refuses new comments). Everything the decision reads is the same for every visitor, so the page stays
 * cacheable. Password-protected posts are left alone until unlocked, as WordPress does with its own comments.
 *
 * Listings (the blog home, archives and search results) show the counters of each listed post that its own page
 * would show Quelora for (decision D37). There a password-protected post is left out whether or not the visitor
 * unlocked it, so the listing is the same for every visitor.
 *
 * While the original `quelora-wp-plugin` is active it keeps injecting its own widget; this plugin then stays out of
 * the page so the widget is never booted twice (specs/widget-integration.md §6.1, decision D43).
 */
final class ActivePage
{
    /**
     * Class of the original plugin, used to detect it.
     */
    public const LEGACY_PLUGIN_CLASS = 'Quelora_Core';

    /** @var Closure(): bool */
    private Closure $legacyPluginActive;

    /**
     * The decision for the queried post id it was made for (0: not a singular view).
     *
     * @var array{0: int, 1: WP_Post|null}|null
     */
    private ?array $decision = null;

    /**
     * The listing decisions made on this request, by post id.
     *
     * @var array<int, bool>
     */
    private array $listed = [];

    /**
     * @param EnabledPostTypes    $types              The post types that take comments.
     * @param PostRepository      $posts              The Quelora posts, read for their comment count.
     * @param (Closure(): bool)|null $legacyPluginActive Whether the original plugin is loaded; detected by default.
     */
    public function __construct(
        private EnabledPostTypes $types,
        private PostRepository $posts,
        ?Closure $legacyPluginActive = null
    ) {
        $this->legacyPluginActive = $legacyPluginActive
            ?? static fn (): bool => class_exists(self::LEGACY_PLUGIN_CLASS, false);
    }

    /**
     * The post the page shows Quelora for, or null. Decided once per queried post.
     */
    public function post(): ?WP_Post
    {
        $queried = is_singular() ? get_queried_object() : null;
        $queriedId = $queried instanceof WP_Post ? $queried->ID : 0;
        if (null === $this->decision || $this->decision[0] !== $queriedId) {
            $this->decision = [$queriedId, $queried instanceof WP_Post ? $this->decide($queried) : null];
        }

        return $this->decision[1];
    }

    /**
     * Whether Quelora is active for the post with this id on the current page.
     */
    public function isActiveFor(int $postId): bool
    {
        $post = $this->post();

        return null !== $post && $post->ID === $postId;
    }

    /**
     * Whether the current request is a listing that shows counters: the blog home, an archive or search results,
     * outside feeds and embeds, while the original plugin is not active.
     */
    public function isListing(): bool
    {
        return (is_home() || is_archive() || is_search())
            && !is_singular()
            && !is_feed()
            && !is_embed()
            && !($this->legacyPluginActive)();
    }

    /**
     * Whether the listing shows the counters of the post with this id. Decided once per post and request.
     */
    public function isListedFor(int $postId): bool
    {
        if (!$this->isListing() || $postId <= 0) {
            return false;
        }
        if (!isset($this->listed[$postId])) {
            $post = get_post($postId);
            $this->listed[$postId] = $post instanceof WP_Post
                && '' === $post->post_password
                && null !== $this->decide($post);
        }

        return $this->listed[$postId];
    }

    /**
     * The checks, cheapest first; the database is read only for a post whose comments are closed.
     */
    private function decide(WP_Post $post): ?WP_Post
    {
        if (
            is_embed()
            || 'publish' !== $post->post_status
            || !$this->types->isEnabled($post->post_type)
            || post_password_required($post)
            || ($this->legacyPluginActive)()
        ) {
            return null;
        }

        return comments_open($post) || $this->hasComments($post) ? $post : null;
    }

    /**
     * Whether the post's Quelora thread has comments. A database fault counts as none: the page renders without the
     * widget rather than failing.
     */
    private function hasComments(WP_Post $post): bool
    {
        try {
            $record = $this->posts->findActiveByEntity(EntityId::fromPostId($post->ID));
        } catch (DatabaseError) {
            return false;
        }

        return null !== $record && $record->commentCount > 0;
    }
}
