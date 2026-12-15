<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export\Documents;

use Quelora\Comments\Cloud\Export\ExtendedJson as Json;

/**
 * The derived `profilecomments` collection, rebuilt from the visible `quelora_comments` rows (specs/data-model.md
 * §9.1): one document per comment, with the comment's `_id` as its own so a new export gives the same ids.
 */
final class ProfileCommentMapper implements DocumentMapper
{
    /**
     * {@inheritDoc}
     */
    public function document(array $row, array $children): array
    {
        $id = Json::oid(Row::text($row, '_id'));

        return [
            '_id' => $id,
            'profile_id' => Json::oid(Row::text($row, 'profile_id')),
            'post_id' => Json::oid(Row::text($row, 'post')),
            'comment_id' => $id,
            'created_at' => Json::date(Row::text($row, 'created_at')),
        ];
    }
}
