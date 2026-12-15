<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Comments;

use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Row;

/**
 * One row of `quelora_comments` (specs/data-model.md §5.1): a top-level comment (`parent` NULL, `root` = own `_id`)
 * or a reply of any depth. Treat as immutable.
 *
 * @immutable
 */
final class CommentRecord
{
    /** `hidden_by` of a comment its author deleted (decision D77). */
    public const HIDDEN_BY_AUTHOR = 'author';

    /** `hidden_by` of a comment a moderator hid. */
    public const HIDDEN_BY_MODERATOR = 'moderator';

    /**
     * `hidden_by` of a comment held for a moderator's approval (specs/frontend-moderation.md §4): invisible and
     * uncounted like a hidden one, until a moderator approves it.
     */
    public const HIDDEN_PENDING = 'pending';

    /**
     * @param string      $id        `_id`, generated before the insert so a top-level comment can be its own root.
     * @param string      $post      `quelora_posts._id`.
     * @param string      $entity    Copy of the post's `entity`.
     * @param string      $profileId Author's `quelora_profiles._id`.
     * @param string      $author    Copy of the profile's `author`.
     * @param string      $text      Cleaned text (§5.3).
     * @param string      $createdAt `datetime(3)`, UTC.
     * @param string      $updatedAt `datetime(3)`, UTC.
     * @param string|null $parent    Direct parent; NULL for a top-level comment.
     * @param string|null $root      Top-level ancestor; may be NULL on legacy rows.
     * @param string|null $hiddenBy  Local only (decision D77): who made the comment invisible, `author` or
     *                               `moderator`, or `pending` while it waits for approval; NULL while it is visible.
     *                               An invisible comment without an origin counts as deleted by its author.
     * @param float|null  $toxicityScore  Local only (decision D25): the `toxicity` score; NULL when not scored.
     * @param array<string, float>|null $toxicityScores Local only: the six toxicity scores; NULL when not scored.
     */
    public function __construct(
        public string $id,
        public string $post,
        public string $entity,
        public string $profileId,
        public string $author,
        public string $text,
        public string $createdAt,
        public string $updatedAt,
        public ?string $parent = null,
        public ?string $root = null,
        public ?string $reference = null,
        public string $language = 'es',
        public int $repliesCount = 0,
        public int $likesCount = 0,
        public bool $visible = true,
        public int $trustSnapshotLevel = 1,
        public float $trustSnapshotInitialScore = 0.0,
        public bool $hasAudio = false,
        public float $rankingScore = 0.0,
        public ?string $hiddenBy = null,
        public ?float $toxicityScore = null,
        public ?array $toxicityScores = null
    ) {
        Guard::objectId($id);
        Guard::objectId($post);
        Guard::objectId($entity);
        Guard::objectId($profileId);
        Guard::nullableObjectId($parent);
        Guard::nullableObjectId($root);
        Guard::nullableOneOf(
            'hidden_by',
            $hiddenBy,
            [self::HIDDEN_BY_AUTHOR, self::HIDDEN_BY_MODERATOR, self::HIDDEN_PENDING]
        );
    }

    /**
     * Whether the comment is invisible because its author deleted it, or for a reason nobody recorded (rows from
     * before decision D77): only a moderator's hide may be undone from the admin, and a pending comment approved.
     */
    public function deletedByAuthor(): bool
    {
        return !$this->visible
            && self::HIDDEN_BY_MODERATOR !== $this->hiddenBy
            && self::HIDDEN_PENDING !== $this->hiddenBy;
    }

    /**
     * Whether the comment waits for a moderator's approval.
     */
    public function pending(): bool
    {
        return !$this->visible && self::HIDDEN_PENDING === $this->hiddenBy;
    }

    /**
     * Whether a moderator hid the comment.
     */
    public function hiddenByModerator(): bool
    {
        return !$this->visible && self::HIDDEN_BY_MODERATOR === $this->hiddenBy;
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
            post: Row::string($row, 'post'),
            entity: Row::string($row, 'entity'),
            profileId: Row::string($row, 'profile_id'),
            author: Row::string($row, 'author'),
            text: Row::string($row, 'text'),
            createdAt: Row::string($row, 'created_at'),
            updatedAt: Row::string($row, 'updated_at'),
            parent: Row::nullableString($row, 'parent'),
            root: Row::nullableString($row, 'root'),
            reference: Row::nullableString($row, 'reference'),
            language: Row::string($row, 'language'),
            repliesCount: Row::int($row, 'repliesCount'),
            likesCount: Row::int($row, 'likesCount'),
            visible: Row::bool($row, 'visible'),
            trustSnapshotLevel: Row::int($row, 'trust_snapshot_level'),
            trustSnapshotInitialScore: Row::float($row, 'trust_snapshot_initial_score'),
            hasAudio: Row::bool($row, 'hasAudio'),
            rankingScore: Row::float($row, 'ranking_score'),
            hiddenBy: Row::nullableString($row, 'hidden_by'),
            toxicityScore: Row::nullableFloat($row, 'toxicity_score'),
            toxicityScores: self::scores(Row::json($row, 'toxicity_scores'))
        );
    }

    /**
     * The stored scores, numbers only; anything else reads as no scores.
     *
     * @param array<mixed>|null $stored
     * @return array<string, float>|null
     */
    private static function scores(?array $stored): ?array
    {
        if (null === $stored) {
            return null;
        }
        $scores = [];
        foreach ($stored as $metric => $score) {
            if (is_int($score) || is_float($score)) {
                $scores[(string) $metric] = (float) $score;
            }
        }

        return $scores;
    }
}
