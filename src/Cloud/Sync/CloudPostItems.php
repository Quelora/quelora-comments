<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Sync;

use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Domain\Posts\WordPressPosts;
use Quelora\Comments\Infrastructure\Id\EntityId;
use WP_Post;

/**
 * The nodes batch-upsert items of WordPress posts (specs/cloud-mode.md §7.1, the older plugin's
 * `format_post_payload`): `nodeId` `post-<id>`, which the cloud hashes to the same `entity` as the plugin
 * (specs/identifiers.md), and the content the local post copies (WordPressPosts::content()). The featured image is
 * not sent: the cloud does not store it.
 *
 * Only public posts of the enabled types qualify (§8; CloudPostVisibility: published without a password): a post that
 * stopped being public since it was queued is left out, and the cloud keeps what it had (the hooks sent it to the
 * cloud's trash).
 */
final class CloudPostItems
{
    /**
     * @param WordPressPosts      $posts      Loads the posts.
     * @param EnabledPostTypes    $types      The post types that take comments.
     * @param CloudPostVisibility $visibility The posts WordPress sent to the cloud's trash.
     */
    public function __construct(
        private WordPressPosts $posts,
        private EnabledPostTypes $types,
        private CloudPostVisibility $visibility
    ) {
    }

    /**
     * Sends the posts to the nodes batch-upsert, then restores those WordPress had sent to the cloud's
     * trash (P5, decision D111): a post published again, or given back its public status, shows in the cloud again.
     * A restore the cloud answers with a 404 (the post was not in its trash) counts as done.
     *
     * @param list<WP_Post> $posts Posts load() returned.
     * @throws CloudFailure When the cloud did not accept a call; the caller's job is retried whole.
     */
    public function send(CloudSyncApi $api, array $posts): void
    {
        if ([] === $posts) {
            return;
        }
        $api->upsertPosts(array_map(fn (WP_Post $post): array => $this->item($post), $posts));
        foreach ($posts as $post) {
            if ($this->visibility->isHidden($post->ID)) {
                $api->setPostTrashed(EntityId::fromPostId($post->ID), false);
                $this->visibility->shown($post->ID);
            }
        }
    }

    /**
     * The post types that take comments now.
     *
     * @return list<string>
     */
    public function enabledTypes(): array
    {
        return $this->types->all();
    }

    /**
     * The public posts among these, of the enabled types (or of those of `$types` that are enabled), in id order,
     * with their terms and meta primed.
     *
     * @param list<int>         $postIds
     * @param list<string>|null $types   Only these enabled types; null for every enabled type.
     * @return list<WP_Post>
     */
    public function load(array $postIds, ?array $types = null): array
    {
        $enabled = $this->types->all();
        $types = null === $types ? $enabled : array_values(array_intersect($enabled, $types));

        return array_values(array_filter(
            $this->posts->findMany(array_values(array_unique($postIds)), $types),
            static fn (WP_Post $post): bool => CloudPostVisibility::isPublic($post)
        ));
    }

    /**
     * The item of a post.
     *
     * @return array{nodeId: string, title: string|null, description: string|null, link: string|null,
     *               tags: list<string>, categories: list<string>, language: string}
     */
    private function item(WP_Post $post): array
    {
        $content = $this->posts->content($post);

        return [
            'nodeId' => 'post-' . $post->ID,
            'title' => $content->title,
            'description' => $content->description,
            'link' => $content->link,
            'tags' => $content->tags,
            'categories' => $content->categories,
            'language' => $content->language,
        ];
    }
}
