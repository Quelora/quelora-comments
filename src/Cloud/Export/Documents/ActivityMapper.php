<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export\Documents;

use Quelora\Comments\Cloud\Export\ExtendedJson as Json;

/**
 * `quelora_activities` → `activities` (specs/data-model.md §8.1, §15.1). `target` is omitted when its four columns are
 * NULL, and each of its fields when NULL (no Mongo default); `target_profile` is never written; `references` has all
 * four fields, NULL as null (their default).
 */
final class ActivityMapper implements DocumentMapper
{
    /**
     * {@inheritDoc}
     */
    public function document(array $row, array $children): array
    {
        $document = [
            '_id' => Json::oid(Row::text($row, '_id')),
            'author' => Row::text($row, 'author'),
            'target_profile_id' => Json::oid(Row::text($row, 'target_profile_id')),
            'profile_id' => Json::oid(Row::text($row, 'profile_id')),
            'author_username' => Row::text($row, 'author_username'),
        ];
        Row::unlessNull($document, 'picture', Row::nullable($row, 'picture'));
        $document['action_type'] = Row::text($row, 'action_type');
        $target = [];
        Row::unlessNull($target, 'type', Row::nullable($row, 'target_type'));
        Row::unlessNull($target, 'id', Json::oidOrNull(Row::nullable($row, 'target_id')));
        Row::unlessNull($target, 'preview', Row::nullable($row, 'target_preview'));
        Row::unlessNull($target, 'author', Row::nullable($row, 'target_author'));
        if ([] !== $target) {
            $document['target'] = $target;
        }
        $document['created_at'] = Json::date(Row::text($row, 'created_at'));
        $document['references'] = [
            'profileId' => Json::oidOrNull(Row::nullable($row, 'references_profileId')),
            'replyId' => Json::oidOrNull(Row::nullable($row, 'references_replyId')),
            'commentId' => Json::oidOrNull(Row::nullable($row, 'references_commentId')),
            'entity' => Json::oidOrNull(Row::nullable($row, 'references_entity')),
        ];

        return $document;
    }
}
