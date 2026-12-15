<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Users;

use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Http\ApiDate;

/**
 * A comment as the original stored it (specs/admin-api.md U3 `CommentDocument`; specs/data-model.md §5.1), with its
 * post populated as `{_id, title, entity}`: the original answered the lean Mongo document.
 *
 * `reference` is left out when NULL (→ omit), `translates` is empty (version 1) and `__v` is 0. The local-only
 * `hidden_by` is not part of the document.
 */
final class CommentDocument
{
    /**
     * @param PostRecord|null $post The comment's post; null leaves `post` null, as an unresolved `populate()` did.
     * @return array<string, mixed>
     */
    public static function of(CommentRecord $comment, ?PostRecord $post): array
    {
        return [
            '_id' => $comment->id,
            'post' => null === $post ? null : ['_id' => $post->id]
                + (null === $post->title ? [] : ['title' => $post->title])
                + ['entity' => $post->entity],
            'entity' => $comment->entity,
            'parent' => $comment->parent,
            'root' => $comment->root,
            'profile_id' => $comment->profileId,
            'author' => $comment->author,
            'text' => $comment->text,
        ] + (null === $comment->reference ? [] : ['reference' => $comment->reference]) + [
            'language' => $comment->language,
            'repliesCount' => $comment->repliesCount,
            'likesCount' => $comment->likesCount,
            'visible' => $comment->visible,
            'trust_snapshot' => [
                'level' => $comment->trustSnapshotLevel,
                'initial_score' => $comment->trustSnapshotInitialScore,
            ],
            'hasAudio' => $comment->hasAudio,
            'ranking_score' => $comment->rankingScore,
            'created_at' => ApiDate::fromSql($comment->createdAt),
            'updated_at' => ApiDate::fromSql($comment->updatedAt),
            'translates' => [],
            '__v' => 0,
        ];
    }
}
