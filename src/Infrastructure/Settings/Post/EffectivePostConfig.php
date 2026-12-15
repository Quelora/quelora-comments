<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Post;

use Quelora\Comments\Infrastructure\Settings\ConfigTree;

/**
 * The configuration that applies to one post: the post's own `config` over the site's post defaults over the
 * Post.config defaults, merged field by field (decision D19).
 *
 * The original resolved whole blocks (`post.config[block] ?? clientPostConfig[block] ?? default`,
 * specs/services.md §0.3), so a post with a `limits` object ignored every site limit; D19 lets a post override only
 * the fields it sets.
 */
final class EffectivePostConfig
{
    /**
     * The complete, sanitized tree.
     *
     * The merged tree goes through PostConfig::validate() so that callers always get every key with a valid value
     * and nothing else; a value invalid in an upper layer falls back to the Post.config default, not to the layer
     * below, which only matters for data written around the validators (a cloud import of a partial config).
     *
     * @param array<mixed> $site Site layer: SitePostConfigStore::current().
     * @param mixed        $post The post's stored `config`; anything but an object counts as no override.
     *
     * @return array<string, mixed>
     */
    public static function resolve(array $site, mixed $post): array
    {
        $merged = ConfigTree::merge(PostConfig::DEFAULTS, $site);
        if (is_array($post)) {
            $merged = ConfigTree::merge($merged, $post);
        }

        return PostConfig::validate($merged);
    }
}
