<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Profiles;

use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Row;

/**
 * One row of `quelora_profiles` (specs/data-model.md §4.1). Treat as immutable.
 *
 * @immutable
 */
final class ProfileRecord
{
    public ProfileSettings $settings;

    /**
     * @param string $id                 `_id`.
     * @param string $author             Identity hash (specs/identifiers.md); never recomputed once stored.
     * @param string $name               Public handle, unique site-wide.
     * @param string $lastActivityDate   `datetime(3)`, UTC.
     * @param string $trustLastCalc      `datetime(3)`, UTC.
     * @param string $lastActivityViewed `datetime(3)`, UTC.
     * @param string $createdAt          `datetime(3)`, UTC.
     * @param string $updatedAt          `datetime(3)`, UTC.
     * @param ProfileSettings|null $settings Null gives the Mongo defaults.
     */
    public function __construct(
        public string $id,
        public string $author,
        public string $name,
        public string $lastActivityDate,
        public string $trustLastCalc,
        public string $lastActivityViewed,
        public string $createdAt,
        public string $updatedAt,
        public ?string $givenName = null,
        public ?string $familyName = null,
        public ?string $email = null,
        public ?string $picture = null,
        public ?string $background = null,
        public ?string $locale = null,
        public int $bookmarksCount = 0,
        public int $commentsCount = 0,
        public int $followersCount = 0,
        public int $followingCount = 0,
        public int $blockedCount = 0,
        public int $likesCount = 0,
        public int $sharesCount = 0,
        public bool $isBanned = false,
        public bool $isDeleted = false,
        public bool $isVerified = false,
        public float $trustScore = 0.0,
        public int $trustLevel = 1,
        ?ProfileSettings $settings = null,
        public ?int $wpUserId = null
    ) {
        Guard::objectId($id);
        $this->settings = $settings ?? new ProfileSettings();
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
            author: Row::string($row, 'author'),
            name: Row::string($row, 'name'),
            lastActivityDate: Row::string($row, 'lastActivityDate'),
            trustLastCalc: Row::string($row, 'trust_last_calc'),
            lastActivityViewed: Row::string($row, 'lastActivityViewed'),
            createdAt: Row::string($row, 'created_at'),
            updatedAt: Row::string($row, 'updated_at'),
            givenName: Row::nullableString($row, 'given_name'),
            familyName: Row::nullableString($row, 'family_name'),
            email: Row::nullableString($row, 'email'),
            picture: Row::nullableString($row, 'picture'),
            background: Row::nullableString($row, 'background'),
            locale: Row::nullableString($row, 'locale'),
            bookmarksCount: Row::int($row, 'bookmarksCount'),
            commentsCount: Row::int($row, 'commentsCount'),
            followersCount: Row::int($row, 'followersCount'),
            followingCount: Row::int($row, 'followingCount'),
            blockedCount: Row::int($row, 'blockedCount'),
            likesCount: Row::int($row, 'likesCount'),
            sharesCount: Row::int($row, 'sharesCount'),
            isBanned: Row::bool($row, 'isBanned'),
            isDeleted: Row::bool($row, 'isDeleted'),
            isVerified: Row::bool($row, 'isVerified'),
            trustScore: Row::float($row, 'trust_score'),
            trustLevel: Row::int($row, 'trust_level'),
            settings: ProfileSettings::fromRow($row),
            wpUserId: Row::nullableInt($row, 'wp_user_id')
        );
    }
}
