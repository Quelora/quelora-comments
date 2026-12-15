<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export\Documents;

use Quelora\Comments\Cloud\Export\ExtendedJson as Json;

/**
 * `quelora_comments` (+ `quelora_comment_translates` as `translates[]`) → `comments` (specs/data-model.md §5.1, §14.6,
 * §15.1). Not exported: `hidden_by` (D77), `toxicity_score` and `toxicity_scores` (D25), all local only, and the
 * child rows' `comment_id` and `position`.
 */
final class CommentMapper implements DocumentMapper
{
    /**
     * {@inheritDoc}
     */
    public function document(array $row, array $children): array
    {
        $document = [
            '_id' => Json::oid(Row::text($row, '_id')),
            'post' => Json::oid(Row::text($row, 'post')),
            'entity' => Json::oid(Row::text($row, 'entity')),
            'parent' => Json::oidOrNull(Row::nullable($row, 'parent')),
            'root' => Json::oidOrNull(Row::nullable($row, 'root')),
            'profile_id' => Json::oid(Row::text($row, 'profile_id')),
            'author' => Row::text($row, 'author'),
            'text' => Row::text($row, 'text'),
        ];
        Row::unlessNull($document, 'reference', Row::nullable($row, 'reference'));
        $document['language'] = Row::text($row, 'language');
        $document['repliesCount'] = Json::number(Row::text($row, 'repliesCount'));
        $document['likesCount'] = Json::number(Row::text($row, 'likesCount'));
        $document['visible'] = Json::bool(Row::text($row, 'visible'));
        $document['trust_snapshot'] = [
            'level' => Json::number(Row::text($row, 'trust_snapshot_level')),
            'initial_score' => Json::number(Row::text($row, 'trust_snapshot_initial_score')),
        ];
        $document['translates'] = array_map(
            static fn (array $translation): array => [
                '_id' => Json::oid(Row::text($translation, '_id')),
                'language' => Row::text($translation, 'language'),
                'text' => Row::text($translation, 'text'),
                'created_at' => Json::date(Row::text($translation, 'created_at')),
            ],
            $children
        );
        // Recordings stay on the site (plan specs/audio-comments.md §14, Q3): the cloud gets the text only.
        $document['hasAudio'] = false;
        $document['ranking_score'] = Json::number(Row::text($row, 'ranking_score'));
        $document['created_at'] = Json::date(Row::text($row, 'created_at'));
        $document['updated_at'] = Json::date(Row::text($row, 'updated_at'));

        return $document;
    }
}
