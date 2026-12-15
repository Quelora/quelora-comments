<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions;

/**
 * Applies the extensions' profile decorators (ProfileDecorator) to a response, after the caches: the comment objects
 * of the thread routes and of a written comment, and the profile of the profile routes (specs/gamification.md §8.4).
 * One call per response, with the distinct profiles it shows. Without a decorator the input comes back untouched.
 */
final class ProfileDecorations
{
    /**
     * @param ExtensionPoints $points The decorators.
     */
    public function __construct(private ExtensionPoints $points)
    {
    }

    /**
     * The comments with their `profile` objects decorated, nested `replies.list` included. A placeholder's empty
     * profile (decision D28) stays empty.
     *
     * @param list<array<string, mixed>> $comments Formatted comments.
     * @return list<array<string, mixed>>
     */
    public function comments(array $comments): array
    {
        if (!$this->points->decorates() || [] === $comments) {
            return $comments;
        }
        $ids = array_values(array_unique(self::profileIds($comments)));
        if ([] === $ids) {
            return $comments;
        }

        return self::applyToComments($comments, $this->points->decorations($ids));
    }

    /**
     * One comment, as a written comment's response carries it.
     *
     * @param array<string, mixed> $comment
     * @return array<string, mixed>
     */
    public function comment(array $comment): array
    {
        return $this->comments([$comment])[0];
    }

    /**
     * A profile object (`_id` first) decorated.
     *
     * @param array<string, mixed> $profile
     * @return array<string, mixed>
     */
    public function profile(array $profile): array
    {
        $id = $profile['_id'] ?? null;
        if (!$this->points->decorates() || !is_string($id)) {
            return $profile;
        }

        return array_replace($profile, $this->points->decorations([$id])[$id] ?? []);
    }

    /**
     * Profile ids of the comments and of their nested replies.
     *
     * @param array<mixed> $comments
     * @return list<string>
     */
    private static function profileIds(array $comments): array
    {
        $ids = [];
        foreach ($comments as $comment) {
            if (!is_array($comment)) {
                continue;
            }
            $profile = $comment['profile'] ?? null;
            if (is_array($profile) && is_string($profile['_id'] ?? null)) {
                $ids[] = $profile['_id'];
            }
            $replies = $comment['replies']['list'] ?? null;
            if (is_array($replies)) {
                array_push($ids, ...self::profileIds($replies));
            }
        }

        return $ids;
    }

    /**
     * @param array<mixed>                        $comments
     * @param array<string, array<string, mixed>> $fields   By profile id.
     * @return list<array<string, mixed>>
     */
    private static function applyToComments(array $comments, array $fields): array
    {
        $decorated = [];
        foreach ($comments as $comment) {
            if (!is_array($comment)) {
                continue;
            }
            $profile = $comment['profile'] ?? null;
            if (is_array($profile) && is_string($profile['_id'] ?? null) && isset($fields[$profile['_id']])) {
                $comment['profile'] = array_replace($profile, $fields[$profile['_id']]);
            }
            if (is_array($comment['replies']['list'] ?? null)) {
                $comment['replies']['list'] = self::applyToComments($comment['replies']['list'], $fields);
            }
            $decorated[] = $comment;
        }

        return $decorated;
    }
}
