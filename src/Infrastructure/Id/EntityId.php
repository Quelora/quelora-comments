<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Id;

use InvalidArgumentException;

/**
 * Derives the `entity` of a post (specs/identifiers.md, "Post entity").
 *
 * The widget, the block editor sidebar and the cloud sync endpoint compute the same value, so the result must never
 * change: `substr(sha256("post-{ID}"), 0, 24)`, or the input itself, lowercased, when it is already 24 hex
 * characters.
 */
final class EntityId
{
    /**
     * The entity of a WordPress post.
     */
    public static function fromPostId(int $postId): string
    {
        if ($postId <= 0) {
            throw new InvalidArgumentException('A post id is a positive integer.');
        }

        return self::fromNodeId('post-' . $postId);
    }

    /**
     * The entity of a node id such as `post-34`, or a 24-hex entity normalized to lowercase.
     */
    public static function fromNodeId(string $nodeId): string
    {
        if (1 === preg_match('/^[0-9a-fA-F]{24}$/D', $nodeId)) {
            return strtolower($nodeId);
        }

        return substr(hash('sha256', $nodeId), 0, 24);
    }
}
