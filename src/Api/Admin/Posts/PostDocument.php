<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Posts;

use Quelora\Comments\Api\Admin\Settings\JsonObjects;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\ApiDate;
use stdClass;

/**
 * A Quelora post in the shapes of the original admin API's post routes (specs/admin-api.md §3.1): the whole stored
 * document, as Mongoose's `toObject()` gives it, and the form's `PostDetail` (P2).
 *
 * `config` is always the post's effective configuration (decision D71: the stored overrides over the site's
 * defaults), complete; the original returned the stored tree, which was complete because it copied the defaults into
 * each post. Text fields that are not set are left out, as MongoDB leaves out unset fields.
 */
final class PostDocument
{
    /**
     * The stored document (`toObject()`): what P3 answers, and what P2 answers for a post it creates.
     *
     * @param array<mixed> $config The effective configuration.
     * @return array<string, mixed>
     */
    public static function document(PostRecord $post, array $config): array
    {
        $document = [
            'deletion' => self::deletion($post),
            '_id' => $post->id,
            'entity' => $post->entity,
            '__v' => 0,
            'cid' => AdminCid::LOCAL,
            'commentCount' => $post->commentCount,
            'config' => JsonObjects::of($config),
            'created_at' => ApiDate::fromSql($post->createdAt),
            'image' => $post->image,
            'likesCount' => $post->likesCount,
            'moreCommentsRef' => $post->moreCommentsRef ?? [],
            'sharesCount' => $post->sharesCount,
            'updated_at' => ApiDate::fromSql($post->updatedAt),
            'viewsCount' => $post->viewsCount,
        ];
        foreach (['reference', 'title', 'link', 'type', 'description'] as $field) {
            if (null !== $post->{$field}) {
                $document[$field] = $post->{$field};
            }
        }
        if (null !== $post->metadata) {
            $document['metadata'] = [] === $post->metadata ? new stdClass() : $post->metadata;
        }

        return $document;
    }

    /**
     * P2's `PostDetail` of a stored post: the original's projection, plus `commentsCount` (the original selected a
     * field that does not exist, specs/admin-api.md Defect D2) and the complete configuration (Defect D5).
     *
     * @param array<mixed> $config The effective configuration.
     * @return array<string, mixed>
     */
    public static function detail(PostRecord $post, array $config): array
    {
        $detail = [
            'id' => $post->id,
            '_id' => $post->id,
            'cid' => AdminCid::LOCAL,
            'entity' => $post->entity,
            'config' => JsonObjects::of($config),
            'created_at' => ApiDate::fromSql($post->createdAt),
            'deletion' => self::deletion($post),
            'likesCount' => $post->likesCount,
            'sharesCount' => $post->sharesCount,
            'commentsCount' => $post->commentCount,
            'updated_at' => ApiDate::fromSql($post->updatedAt),
            'stats' => self::stats($post),
        ];
        foreach (['reference', 'title', 'description', 'link'] as $field) {
            if (null !== $post->{$field}) {
                $detail[$field] = $post->{$field};
            }
        }

        return $detail;
    }

    /**
     * P1's `PostRow`: the original's projection (`entity title description created_at config likesCount
     * sharesCount commentsCount deletion cid reference _id deleted_at`) with the two fields it named but did not have
     * (specs/admin-api.md Defect D2): `commentsCount`, the comment count, and `deleted_at`, when the post went to the
     * trash (null when active).
     *
     * @param array<mixed> $config The effective configuration.
     * @return array<string, mixed>
     */
    public static function row(PostRecord $post, array $config): array
    {
        $row = [
            '_id' => $post->id,
            'cid' => AdminCid::LOCAL,
            'entity' => $post->entity,
            'config' => JsonObjects::of($config),
            'created_at' => ApiDate::fromSql($post->createdAt),
            'deletion' => self::deletion($post),
            'likesCount' => $post->likesCount,
            'sharesCount' => $post->sharesCount,
            'commentsCount' => $post->commentCount,
            'deleted_at' => null === $post->deletionMovedToTrashAt
                ? null
                : ApiDate::fromSql($post->deletionMovedToTrashAt),
        ];
        foreach (['reference', 'title', 'description'] as $field) {
            if (null !== $post->{$field}) {
                $row[$field] = $post->{$field};
            }
        }

        return $row;
    }

    /**
     * P2's answer for a post it created: the whole document with the detail's additions.
     *
     * @param array<mixed> $config The effective configuration.
     * @return array<string, mixed>
     */
    public static function created(PostRecord $post, array $config): array
    {
        return ['id' => $post->id]
            + self::document($post, $config)
            + ['commentsCount' => $post->commentCount, 'stats' => self::stats($post)];
    }

    /**
     * @return array<string, mixed>
     */
    private static function deletion(PostRecord $post): array
    {
        return [
            'movedBy' => $post->deletionMovedBy,
            'movedToTrashAt' => null === $post->deletionMovedToTrashAt
                ? null
                : ApiDate::fromSql($post->deletionMovedToTrashAt),
            'scheduledPurgeAt' => null === $post->deletionScheduledPurgeAt
                ? null
                : ApiDate::fromSql($post->deletionScheduledPurgeAt),
            'status' => $post->deletionStatus,
        ];
    }

    /**
     * @return array{likesCount: int, sharesCount: int, commentsCount: int}
     */
    private static function stats(PostRecord $post): array
    {
        return [
            'likesCount' => $post->likesCount,
            'sharesCount' => $post->sharesCount,
            'commentsCount' => $post->commentCount,
        ];
    }
}
