<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Posts;

use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostContent;
use WP_Error;
use WP_Post;

/**
 * Reads WordPress posts: lookups and the content a Quelora post copies, with the functions the original plugin's
 * sync used (`format_post_payload` in quelora-wp-plugin/includes/class-quelora-sync.php).
 */
final class WordPressPosts
{
    /**
     * Status of the posts that take comments: the original sync sent published posts only.
     */
    public const PUBLISHED = 'publish';

    /**
     * The post with this id, or null.
     */
    public function find(int $postId): ?WP_Post
    {
        if ($postId <= 0) {
            return null;
        }
        $post = get_post($postId);

        return $post instanceof WP_Post ? $post : null;
    }

    /**
     * Several posts at once, with their terms and meta primed in the object cache, so copying their content costs no
     * query per post. Posts that are no longer published are left out.
     *
     * @param list<int>    $postIds
     * @param list<string> $postTypes The types they may have (get_posts() defaults to `post` only).
     * @return list<WP_Post> In id order.
     */
    public function findMany(array $postIds, array $postTypes): array
    {
        if ([] === $postIds || [] === $postTypes) {
            return [];
        }
        return get_posts([
            'include' => $postIds,
            'post_type' => $postTypes,
            'post_status' => self::PUBLISHED,
            'numberposts' => count($postIds),
            'orderby' => 'ID',
            'order' => 'ASC',
            // get_posts() suppresses the query filters by default.
        ]);
    }

    /**
     * What the Quelora post copies from the WordPress post.
     */
    public function content(WP_Post $post): PostContent
    {
        $link = get_permalink($post->ID);
        $image = get_the_post_thumbnail_url($post, 'full');

        return new PostContent(
            self::plainText(get_the_title($post->ID)),
            is_string($link) ? $link : null,
            self::plainText(get_the_excerpt($post)),
            is_string($image) && '' !== $image ? $image : null,
            self::names(wp_get_post_tags($post->ID, ['fields' => 'names'])),
            self::names(wp_get_post_categories($post->ID, ['fields' => 'names'])),
            get_locale()
        );
    }

    /**
     * Plain text from WordPress's display text: `the_title` and `get_the_excerpt` texturize (`&#8217;`) and encode
     * entities, and the Quelora post stores what readers see, shown as text by the widget and the admin app.
     * Entities are decoded before tags are stripped, so an encoded tag never becomes markup.
     */
    private static function plainText(string $html): string
    {
        return wp_strip_all_tags(html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Term names from a terms query, which yields an error for a taxonomy the post type does not use.
     *
     * @param mixed $terms
     * @return list<string>
     */
    private static function names(mixed $terms): array
    {
        if ($terms instanceof WP_Error || !is_array($terms)) {
            return [];
        }

        return array_values(array_filter($terms, 'is_string'));
    }
}
