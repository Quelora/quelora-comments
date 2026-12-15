<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export\Documents;

use InvalidArgumentException;
use Quelora\Comments\Cloud\Export\ExtendedJson as Json;

/**
 * The collections whose rows map field for field, with no nesting or defaults: likes, bookmarks, shares, blocks
 * (specs/data-model.md §6), followers and follow requests (§14.1, §14.2). Each field is copied from the column of the
 * same name with its kind.
 */
final class FlatMapper implements DocumentMapper
{
    /** An ObjectId column. */
    public const OID = 'oid';

    /** A text column. */
    public const TEXT = 'text';

    /** A `datetime(3)` column. */
    public const DATE = 'date';

    /** A nullable `datetime(3)` column whose field has no Mongo default: omitted when NULL. */
    public const DATE_OR_OMIT = 'date?';

    /**
     * @param array<string, string> $fields The document's fields in order, each with its kind.
     */
    public function __construct(private array $fields)
    {
    }

    /**
     * `profilelikes` (§6.1).
     */
    public static function likes(): self
    {
        return new self([
            '_id' => self::OID,
            'profile_id' => self::OID,
            'fk_id' => self::OID,
            'fk_type' => self::TEXT,
            'created_at' => self::DATE,
        ]);
    }

    /**
     * `profilebookmarks` and `profileshares` (§6.2, §6.3).
     */
    public static function postRelations(): self
    {
        return new self([
            '_id' => self::OID,
            'profile_id' => self::OID,
            'post_id' => self::OID,
            'created_at' => self::DATE,
        ]);
    }

    /**
     * `profileblocks` (§6.4).
     */
    public static function blocks(): self
    {
        return new self([
            '_id' => self::OID,
            'blocker_id' => self::OID,
            'blocked_id' => self::OID,
            'blocked_author' => self::TEXT,
            'created_at' => self::DATE,
            'reason' => self::TEXT,
        ]);
    }

    /**
     * `profilefollowers` (§14.1).
     */
    public static function followers(): self
    {
        return new self([
            '_id' => self::OID,
            'profile_id' => self::OID,
            'follower_id' => self::OID,
            'created_at' => self::DATE,
        ]);
    }

    /**
     * `profilefollowrequests` (§14.2).
     */
    public static function followRequests(): self
    {
        return new self([
            '_id' => self::OID,
            'profile_id' => self::OID,
            'target_id' => self::OID,
            'status' => self::TEXT,
            'created_at' => self::DATE,
            'responded_at' => self::DATE_OR_OMIT,
        ]);
    }

    /**
     * {@inheritDoc}
     *
     * @throws InvalidArgumentException When a kind is unknown (a programming error).
     */
    public function document(array $row, array $children): array
    {
        $document = [];
        foreach ($this->fields as $field => $kind) {
            switch ($kind) {
                case self::OID:
                    $document[$field] = Json::oid(Row::text($row, $field));
                    break;
                case self::TEXT:
                    $document[$field] = Row::text($row, $field);
                    break;
                case self::DATE:
                    $document[$field] = Json::date(Row::text($row, $field));
                    break;
                case self::DATE_OR_OMIT:
                    Row::unlessNull($document, $field, Json::dateOrNull(Row::nullable($row, $field)));
                    break;
                default:
                    throw new InvalidArgumentException('Unknown field kind.');
            }
        }

        return $document;
    }
}
