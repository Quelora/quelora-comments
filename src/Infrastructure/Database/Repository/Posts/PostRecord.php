<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Posts;

use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Row;

/**
 * One row of `quelora_posts` (specs/data-model.md §3.1). Treat as immutable: repositories return new records.
 *
 * @immutable
 */
final class PostRecord
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_TRASH = 'trash';
    public const STATUS_PURGED = 'purged';

    /** @var list<string> */
    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_TRASH, self::STATUS_PURGED];

    /**
     * @param string                    $id              `_id`.
     * @param string                    $entity          Hash of `post-{ID}` (specs/identifiers.md).
     * @param array<mixed>              $config          Post configuration tree (§10); `{}` when empty.
     * @param string                    $createdAt       `datetime(3)`, UTC.
     * @param string                    $updatedAt       `datetime(3)`, UTC.
     * @param array<mixed>|null         $moreCommentsRef NULL ≡ `[]`.
     * @param array<mixed>|null         $metadata        NULL ≡ `{}`.
     */
    public function __construct(
        public string $id,
        public string $entity,
        public array $config,
        public string $createdAt,
        public string $updatedAt,
        public ?string $reference = null,
        public ?string $title = null,
        public ?string $link = null,
        public ?string $type = null,
        public ?string $description = null,
        public ?string $image = null,
        public int $sharesCount = 0,
        public int $commentCount = 0,
        public int $likesCount = 0,
        public int $viewsCount = 0,
        public ?array $moreCommentsRef = null,
        public ?array $metadata = null,
        public string $deletionStatus = self::STATUS_ACTIVE,
        public ?string $deletionMovedToTrashAt = null,
        public ?string $deletionScheduledPurgeAt = null,
        public ?string $deletionMovedBy = null,
        public ?int $deletionMovedByWpUserId = null,
        public ?int $wpPostId = null
    ) {
        Guard::objectId($id);
        Guard::objectId($entity);
        Guard::nullableObjectId($deletionMovedBy);
        Guard::oneOf('deletion_status', $deletionStatus, self::STATUSES);
    }

    /**
     * Builds a record from a `SELECT *` row.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: Row::string($row, '_id'),
            entity: Row::string($row, 'entity'),
            config: Row::json($row, 'config') ?? [],
            createdAt: Row::string($row, 'created_at'),
            updatedAt: Row::string($row, 'updated_at'),
            reference: Row::nullableString($row, 'reference'),
            title: Row::nullableString($row, 'title'),
            link: Row::nullableString($row, 'link'),
            type: Row::nullableString($row, 'type'),
            description: Row::nullableString($row, 'description'),
            image: Row::nullableString($row, 'image'),
            sharesCount: Row::int($row, 'sharesCount'),
            commentCount: Row::int($row, 'commentCount'),
            likesCount: Row::int($row, 'likesCount'),
            viewsCount: Row::int($row, 'viewsCount'),
            moreCommentsRef: Row::json($row, 'moreCommentsRef'),
            metadata: Row::json($row, 'metadata'),
            deletionStatus: Row::string($row, 'deletion_status'),
            deletionMovedToTrashAt: Row::nullableString($row, 'deletion_movedToTrashAt'),
            deletionScheduledPurgeAt: Row::nullableString($row, 'deletion_scheduledPurgeAt'),
            deletionMovedBy: Row::nullableString($row, 'deletion_movedBy'),
            deletionMovedByWpUserId: Row::nullableInt($row, 'deletion_movedBy_wp_user_id'),
            wpPostId: Row::nullableInt($row, 'wp_post_id')
        );
    }
}
