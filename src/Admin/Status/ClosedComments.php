<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Status;

use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use WP_Post;

/**
 * Whether WordPress keeps comments closed, which leaves Quelora out of the pages (ActivePage) without a word: the
 * admin app tells administrators, with links to the two places where comments are opened.
 *
 * Comments count as closed when none of the newest published posts of any enabled type takes them. One open post is
 * enough to say nothing: closing comments on some posts is a choice. So is closing them after some days, a setting of
 * WordPress, and a post it closed counts as open. Pages are closed unless their author opens them, so closed pages say
 * nothing about the site unless pages are the only enabled type.
 */
final class ClosedComments
{
    /** Published posts read of each type, newest first. */
    public const LATEST = 10;

    private const PAGE = 'page';

    /**
     * @param EnabledPostTypes $types The post types that take Quelora comments.
     */
    public function __construct(private EnabledPostTypes $types)
    {
    }

    /**
     * What is closed and where to open it, or null while there is nothing to say: `newPosts`, whether posts are
     * created with comments closed; `published`, whether the newest published posts have them closed.
     *
     * @return array{newPosts: bool, published: bool, settingsUrl: string, postsUrl: string}|null
     */
    public function current(): ?array
    {
        $types = $this->types->all();
        $onlyPages = [self::PAGE] === $types;
        $closedType = null;
        foreach ($types as $type) {
            $latest = $this->latest($type);
            foreach ($latest as $post) {
                if ($this->isOpen($post)) {
                    return null;
                }
            }
            if ([] !== $latest && (self::PAGE !== $type || $onlyPages)) {
                $closedType ??= $type;
            }
        }
        // WordPress creates pages with comments closed whatever the setting says.
        $newPosts = [] !== $types && !$onlyPages && 'open' !== get_option('default_comment_status');
        if (null === $closedType && !$newPosts) {
            return null;
        }

        return [
            'newPosts' => $newPosts,
            'published' => null !== $closedType,
            'settingsUrl' => admin_url('options-discussion.php'),
            'postsUrl' => admin_url(
                null === $closedType || 'post' === $closedType ? 'edit.php' : 'edit.php?post_type=' . $closedType
            ),
        ];
    }

    /**
     * @return list<WP_Post>
     */
    private function latest(string $type): array
    {
        return array_values(get_posts([
            'post_type' => $type,
            'post_status' => 'publish',
            'numberposts' => self::LATEST,
            'orderby' => 'date',
            'order' => 'DESC',
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ]));
    }

    /**
     * Whether the post takes comments, or took them until WordPress closed it for its age.
     */
    private function isOpen(WP_Post $post): bool
    {
        return comments_open($post)
            || ('open' === $post->comment_status && (bool) get_option('close_comments_for_old_posts'));
    }
}
