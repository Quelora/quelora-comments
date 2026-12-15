<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Comments;

use Closure;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Counters;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\Repository\SearchText;
use Quelora\Comments\Infrastructure\Database\RowNotFound;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Database\Transaction;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table; caching is the domain layer's choice.

/**
 * `quelora_comments`: rows, thread pages and every write that changes visibility, with its counters
 * (specs/data-model.md §5.3, §5.4, §12).
 *
 * One rule keeps the counters equal to the recount formulas of §12.3 (decision D6): whenever a comment becomes
 * visible or stops being visible, in the same transaction, the post's `commentCount`, the author's `commentsCount`
 * and, for a reply, the parent's `repliesCount` move by one. The original applies only part of this (§17-D4, D5:
 * an owner deleting a reply changes nothing, a moderator hide never touches `commentCount`); the local rule is
 * decision D6.
 */
final class CommentRepository extends Repository
{
    /**
     * Upper bound of `_id` for a first page sorted newest first: `~` sorts after every hex digit in ascii_bin.
     */
    private const AFTER_LAST_ID = '~';

    /**
     * @param wpdb          $db          WordPress database access.
     * @param TableRegistry $tables      Table names of the current site.
     * @param Counters      $counters    Counter updates.
     * @param Transaction   $transaction Transaction around each write and its counters.
     * @param Clock         $clock       Time source for stored dates.
     */
    public function __construct(
        wpdb $db,
        TableRegistry $tables,
        private Counters $counters,
        private Transaction $transaction,
        private Clock $clock
    ) {
        parent::__construct($db, $tables);
    }

    /**
     * Stores a new comment or reply and, when it is visible, counts it: post `commentCount` + 1, author
     * `commentsCount` + 1 and, for a reply, parent `repliesCount` + 1 (§12.1, create comment / create reply).
     *
     * @throws DuplicateRow  On `PRIMARY`.
     * @throws DatabaseError
     */
    public function insert(CommentRecord $comment): void
    {
        $this->transaction->run(function () use ($comment): void {
            $this->insertRow(TableRegistry::COMMENTS, [
                '_id' => $comment->id,
                'post' => $comment->post,
                'entity' => $comment->entity,
                'parent' => $comment->parent,
                'root' => $comment->root,
                'profile_id' => $comment->profileId,
                'author' => $comment->author,
                'text' => $comment->text,
                'reference' => $comment->reference,
                'language' => $comment->language,
                'repliesCount' => $comment->repliesCount,
                'likesCount' => $comment->likesCount,
                'visible' => $comment->visible,
                'trust_snapshot_level' => $comment->trustSnapshotLevel,
                'trust_snapshot_initial_score' => $comment->trustSnapshotInitialScore,
                'hasAudio' => $comment->hasAudio,
                'ranking_score' => $comment->rankingScore,
                'created_at' => $comment->createdAt,
                'updated_at' => $comment->updatedAt,
                // An invisible comment always records who removed it; unknown means its author (decision D77).
                'hidden_by' => $comment->visible ? null : ($comment->hiddenBy ?? CommentRecord::HIDDEN_BY_AUTHOR),
                'toxicity_score' => $comment->toxicityScore,
                'toxicity_scores' => self::encodeScores($comment->toxicityScores),
            ]);
            if ($comment->visible) {
                $this->countVisibility($comment, 1);
            }
        });
    }

    /**
     * @throws DatabaseError
     */
    public function findById(string $id): ?CommentRecord
    {
        $table = $this->table(TableRegistry::COMMENTS);
        $wpdb = $this->db;
        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE _id = %s', $table, Guard::objectId($id)),
            ARRAY_A
        );
        $row = $this->oneRow($row, $table);

        return null === $row ? null : CommentRecord::fromRow($row);
    }

    /**
     * The comments among the ids, whatever their post and visibility (the batch like state of the widget), keyed by
     * id; unknown ids are absent.
     *
     * @param list<string> $ids At most MAX_PAGE ids.
     * @return array<string, CommentRecord>
     * @throws DatabaseError
     */
    public function findByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map([Guard::class, 'objectId'], array_slice($ids, 0, self::MAX_PAGE))));
        if ([] === $ids) {
            return [];
        }
        $table = $this->table(TableRegistry::COMMENTS);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE _id IN (' . implode(', ', array_fill(0, count($ids), '%s')) . ')',
                array_merge([$table], $ids)
            ),
            ARRAY_A
        );
        $found = [];
        foreach (self::records($this->allRows($rows, $table)) as $comment) {
            $found[$comment->id] = $comment;
        }

        return $found;
    }

    /**
     * Owner edit: new text and language, `updated_at` = now; `ranking_score` is not recomputed (§5.3). The toxicity
     * scores become the new text's (decision D25; NULL when it was not scored), where the original kept none. The
     * caller checks ownership, visibility and the edit window.
     *
     * @param array<string, float>|null $toxicityScores The six scores of the new text; null when not scored.
     * @throws DatabaseError
     */
    public function edit(
        string $id,
        string $text,
        string $language,
        ?float $toxicityScore,
        ?array $toxicityScores
    ): ?CommentRecord {
        $exists = $this->updateRow(TableRegistry::COMMENTS, $id, [
            'text' => $text,
            'language' => $language,
            'toxicity_score' => $toxicityScore,
            'toxicity_scores' => self::encodeScores($toxicityScores),
            'updated_at' => $this->now(),
        ]);

        return $exists ? $this->findById($id) : null;
    }

    /**
     * Owner delete (§5.3): the comment stops being visible, is uncounted and records its author as the origin
     * (`hidden_by`, decision D77). A pending comment is withdrawn: its origin becomes its author's, so it can no longer
     * be approved, and `$changed` is not called (it never was public; plan specs/audio-comments.md §9). Any other
     * invisible comment is returned unchanged, whoever removed it. The caller checks ownership and
     * `editing.allow_delete`.
     *
     * @param (Closure(CommentRecord): void)|null $changed Called inside the transaction with the deleted comment
     *                                                  when the delete changed it.
     * @throws RowNotFound   `Comment not found`.
     * @throws DatabaseError
     */
    public function deleteByOwner(string $id, ?Closure $changed = null): CommentRecord
    {
        return $this->setVisible($id, CommentRecord::HIDDEN_BY_AUTHOR, true, $changed);
    }

    /**
     * Personal-data erasure of one comment's content: the text becomes `$text` (the removal placeholder), `author`
     * the erased profile's new hash, and the toxicity scores computed from the old text and `reference` are cleared.
     * Visibility, counters and `updated_at` are not touched: the caller removes a visible comment first. Returns
     * whether the comment exists.
     *
     * @throws DatabaseError
     */
    public function eraseContent(string $id, string $text, string $author): bool
    {
        return $this->updateRow(TableRegistry::COMMENTS, $id, [
            'text' => $text,
            'author' => $author,
            'reference' => null,
            'toxicity_score' => null,
            'toxicity_scores' => null,
        ]);
    }

    /**
     * Clears `hasAudio` once a comment's recording is deleted (plan specs/audio-comments.md §9). Visibility, counters
     * and `updated_at` are not touched. Returns whether the comment exists.
     *
     * @throws DatabaseError
     */
    public function clearAudio(string $id): bool
    {
        return $this->updateRow(TableRegistry::COMMENTS, $id, ['hasAudio' => false]);
    }

    /**
     * Static `hide` (moderator): idempotent; uncounts the comment when it was visible and records the moderator as
     * the origin. A comment already invisible keeps its origin: hiding a comment its author deleted does not make it
     * a moderator's hide. Hiding a pending comment rejects it: its origin becomes the moderator's, nothing is counted
     * (it never was) and `$changed` is not called (it never was public; specs/frontend-moderation.md §4).
     * `updated_at` is kept (decision D52): a moderator's hide must not make the comment look edited once it is shown
     * again.
     *
     * @param (Closure(CommentRecord): void)|null $changed  Called inside the transaction with the hidden comment
     *                                                   when the hide changed it.
     * @param (Closure(CommentRecord): void)|null $rejected Called inside the transaction with a pending comment the
     *                                                   hide rejected (an audio comment's recording goes with it).
     * @throws RowNotFound   `Comment not found`.
     * @throws DatabaseError
     */
    public function hide(string $id, ?Closure $changed = null, ?Closure $rejected = null): CommentRecord
    {
        return $this->setVisible(
            $id,
            CommentRecord::HIDDEN_BY_MODERATOR,
            false,
            $changed,
            CommentRecord::HIDDEN_BY_MODERATOR,
            $rejected
        );
    }

    /**
     * Static `unhide` (moderator): idempotent; counts the comment again when a moderator had hidden it, and clears
     * the origin. A comment its author deleted (or one whose origin is unknown) stays as it is: only a moderator's
     * hide is undone (decision D77). A parent that no longer exists is skipped, as in the original (the counter
     * update matches no row). `updated_at` is kept (decision D52).
     *
     * @param (Closure(CommentRecord): void)|null $changed Called inside the transaction with the shown comment when
     *                                                  the unhide changed it.
     * @throws RowNotFound     `Comment not found`.
     * @throws DeletedByAuthor When the comment was deleted by its author; nothing changed.
     * @throws PendingApproval When the comment waits for approval, which approve() gives; nothing changed.
     * @throws DatabaseError
     */
    public function unhide(string $id, ?Closure $changed = null): CommentRecord
    {
        return $this->setVisible($id, null, false, $changed, CommentRecord::HIDDEN_BY_MODERATOR);
    }

    /**
     * A moderator approves a pending comment (specs/frontend-moderation.md §4): idempotent; it becomes visible and
     * counted and its origin is cleared, `updated_at` kept (decision D52), as unhide() does for a hidden one.
     *
     * @param (Closure(CommentRecord): void)|null $changed Called inside the transaction with the approved comment
     *                                                  when the approval changed it.
     * @throws RowNotFound     `Comment not found`.
     * @throws DeletedByAuthor When the comment was deleted by its author; nothing changed.
     * @throws NotPending      When a moderator hid the comment; nothing changed.
     * @throws DatabaseError
     */
    public function approve(string $id, ?Closure $changed = null): CommentRecord
    {
        return $this->setVisible($id, null, false, $changed, CommentRecord::HIDDEN_PENDING);
    }

    /**
     * Static `incrementLikes`; returns whether the comment exists.
     *
     * @throws DatabaseError
     */
    public function incrementLikes(string $id): bool
    {
        return $this->counters->add(TableRegistry::COMMENTS, 'likesCount', $id, 1);
    }

    /**
     * Static `decrementLikes`; returns whether the comment exists.
     *
     * @throws DatabaseError
     */
    public function decrementLikes(string $id): bool
    {
        return $this->counters->add(TableRegistry::COMMENTS, 'likesCount', $id, -1);
    }

    /**
     * Static `incrementReplies`; returns whether the comment exists.
     *
     * @throws DatabaseError
     */
    public function incrementReplies(string $id): bool
    {
        return $this->counters->add(TableRegistry::COMMENTS, 'repliesCount', $id, 1);
    }

    /**
     * Static `decrementReplies`; returns whether the comment exists.
     *
     * @throws DatabaseError
     */
    public function decrementReplies(string $id): bool
    {
        return $this->counters->add(TableRegistry::COMMENTS, 'repliesCount', $id, -1);
    }

    /**
     * A page of a post's top-level comments sorted by `_id` (creation order), after the cursor.
     *
     * @param string|null $afterId     `_id` of the last comment of the previous page; null for the first page.
     * @param bool        $newestFirst Sort newest first (`_id` descending) or oldest first.
     * @param bool        $visibleOnly Skip deleted and hidden comments.
     * @return list<CommentRecord>
     * @throws DatabaseError
     */
    public function pageTopLevel(
        string $postId,
        ?string $afterId,
        bool $newestFirst,
        int $limit,
        bool $visibleOnly = true
    ): array {
        $table = $this->table(TableRegistry::COMMENTS);
        $cursor = $this->cursor($afterId, $newestFirst);
        $wpdb = $this->db;
        // `visible >= 1` keeps visible rows only, `visible >= 0` keeps all: one statement for both cases.
        if ($newestFirst) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE post = %s AND parent IS NULL AND visible >= %d AND _id < %s
                    ORDER BY _id DESC LIMIT %d',
                    $table,
                    Guard::objectId($postId),
                    $visibleOnly ? 1 : 0,
                    $cursor,
                    self::limit($limit)
                ),
                ARRAY_A
            );
        } else {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE post = %s AND parent IS NULL AND visible >= %d AND _id > %s
                    ORDER BY _id ASC LIMIT %d',
                    $table,
                    Guard::objectId($postId),
                    $visibleOnly ? 1 : 0,
                    $cursor,
                    self::limit($limit)
                ),
                ARRAY_A
            );
        }

        return self::records($this->allRows($rows, $table));
    }

    /**
     * A page of the direct replies of a comment sorted by `_id`, after the cursor.
     *
     * @param string|null $afterId     `_id` of the last reply of the previous page; null for the first page.
     * @param bool        $newestFirst Sort newest first (`_id` descending) or oldest first.
     * @param bool        $visibleOnly Skip deleted and hidden replies.
     * @return list<CommentRecord>
     * @throws DatabaseError
     */
    public function pageReplies(
        string $parentId,
        ?string $afterId,
        bool $newestFirst,
        int $limit,
        bool $visibleOnly = true
    ): array {
        $table = $this->table(TableRegistry::COMMENTS);
        $cursor = $this->cursor($afterId, $newestFirst);
        $wpdb = $this->db;
        if ($newestFirst) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE parent = %s AND visible >= %d AND _id < %s ORDER BY _id DESC LIMIT %d',
                    $table,
                    Guard::objectId($parentId),
                    $visibleOnly ? 1 : 0,
                    $cursor,
                    self::limit($limit)
                ),
                ARRAY_A
            );
        } else {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE parent = %s AND visible >= %d AND _id > %s ORDER BY _id ASC LIMIT %d',
                    $table,
                    Guard::objectId($parentId),
                    $visibleOnly ? 1 : 0,
                    $cursor,
                    self::limit($limit)
                ),
                ARRAY_A
            );
        }

        return self::records($this->allRows($rows, $table));
    }

    /**
     * A page of a profile's visible comments, newest first, after `$lastId` (the original `getMoreComments`
     * paginator over ProfileComment, which only holds comments not deleted by their owner; §4.4, §9.1).
     *
     * @return list<CommentRecord>
     * @throws DatabaseError
     */
    public function pageByProfile(string $profileId, ?string $lastId, int $limit): array
    {
        $table = $this->table(TableRegistry::COMMENTS);
        $wpdb = $this->db;
        if (null === $lastId) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE profile_id = %s AND visible = 1
                    ORDER BY created_at DESC, _id DESC LIMIT %d',
                    $table,
                    Guard::objectId($profileId),
                    self::limit($limit)
                ),
                ARRAY_A
            );
        } else {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE profile_id = %s AND visible = 1
                    AND created_at < (SELECT c.created_at FROM %i AS c WHERE c._id = %s)
                    ORDER BY created_at DESC, _id DESC LIMIT %d',
                    $table,
                    Guard::objectId($profileId),
                    $table,
                    Guard::objectId($lastId),
                    self::limit($limit)
                ),
                ARRAY_A
            );
        }

        return self::records($this->allRows($rows, $table));
    }

    /**
     * A page of a profile's visible comments whose text contains `$contains` (ignoring case and accents, sent
     * hex-encoded: SearchText), newest first, after `$lastId`: the `type=comments` search of a profile
     * (specs/public-api.md §6). An empty `$contains` matches every comment. A substring match replaces the original's
     * text index; it only reads the rows of one profile.
     *
     * @return list<CommentRecord>
     * @throws DatabaseError
     */
    public function searchByProfile(string $profileId, ?string $lastId, string $contains, int $limit): array
    {
        $table = $this->table(TableRegistry::COMMENTS);
        $wpdb = $this->db;
        $cursor = null === $lastId ? '' : Guard::objectId($lastId);
        $pattern = SearchText::contains($wpdb, $contains);
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM %i WHERE profile_id = %s AND visible = 1
                AND (%s = '' OR created_at < (SELECT c.created_at FROM %i AS c WHERE c._id = %s))
                AND (%s = '' OR text LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci)
                ORDER BY created_at DESC, _id DESC LIMIT %d",
                $table,
                Guard::objectId($profileId),
                $cursor,
                $table,
                $cursor,
                $pattern,
                $pattern,
                self::limit($limit)
            ),
            ARRAY_A
        );

        return self::records($this->allRows($rows, $table));
    }

    /**
     * Makes a comment visible (`$hiddenBy` null) or invisible under a row lock, counting the change once.
     *
     * @param string|null $hiddenBy Who makes it invisible (CommentRecord::HIDDEN_BY_*), or null to show it.
     * @param bool        $touch    Whether `updated_at` becomes now (the owner's delete) or is kept (a moderator,
     *                              D52).
     * @param (Closure(CommentRecord): void)|null $changed Called inside the transaction with the updated comment
     *                              when the visibility changed.
     * @param string      $from     When showing: the origin the comment must have, a moderator's hide (unhide) or
     *                              the pending state (approve).
     * @param (Closure(CommentRecord): void)|null $rejected Called inside the transaction when a moderator's hide
     *                              rejected a pending comment.
     * @throws RowNotFound
     * @throws DeletedByAuthor When showing a comment its author deleted.
     * @throws PendingApproval When unhiding a pending comment.
     * @throws NotPending      When approving a comment a moderator hid.
     * @throws DatabaseError
     */
    private function setVisible(
        string $id,
        ?string $hiddenBy,
        bool $touch,
        ?Closure $changed,
        string $from = CommentRecord::HIDDEN_BY_MODERATOR,
        ?Closure $rejected = null
    ): CommentRecord {
        $change = function () use ($id, $hiddenBy, $touch, $changed, $from, $rejected): CommentRecord {
            $visible = null === $hiddenBy;
            $table = $this->table(TableRegistry::COMMENTS);
            $wpdb = $this->db;
            // FOR UPDATE: two moderators (or an owner and a moderator) acting at once must not both count it.
            $row = $wpdb->get_row(
                $wpdb->prepare('SELECT * FROM %i WHERE _id = %s FOR UPDATE', $table, Guard::objectId($id)),
                ARRAY_A
            );
            $row = $this->oneRow($row, $table);
            if (null === $row) {
                throw new RowNotFound('Comment not found');
            }
            $comment = CommentRecord::fromRow($row);
            if (!$visible && $comment->pending()) {
                // A pending comment was never public: the moderator rejects it, or its author withdraws it.
                $rejectedComment = $this->reject($comment, (string) $hiddenBy);
                if (null !== $rejected && CommentRecord::HIDDEN_BY_MODERATOR === $hiddenBy) {
                    $rejected($rejectedComment);
                    $rejectedComment = $this->findById($comment->id) ?? $rejectedComment;
                }

                return $rejectedComment;
            }
            if ($comment->visible === $visible) {
                return $comment;
            }
            if ($comment->deletedByAuthor()) {
                throw new DeletedByAuthor();
            }
            if (CommentRecord::HIDDEN_BY_MODERATOR === $from && $comment->pending()) {
                throw new PendingApproval();
            }
            if (CommentRecord::HIDDEN_PENDING === $from && !$comment->pending()) {
                throw new NotPending();
            }

            if ($visible) {
                $updated = $wpdb->query(
                    $wpdb->prepare('UPDATE %i SET visible = 1, hidden_by = NULL WHERE _id = %s', $table, $comment->id)
                );
            } elseif ($touch) {
                $updated = $wpdb->query(
                    $wpdb->prepare(
                        'UPDATE %i SET visible = 0, hidden_by = %s, updated_at = %s WHERE _id = %s',
                        $table,
                        $hiddenBy,
                        $this->now(),
                        $comment->id
                    )
                );
            } else {
                $updated = $wpdb->query(
                    $wpdb->prepare(
                        'UPDATE %i SET visible = 0, hidden_by = %s WHERE _id = %s',
                        $table,
                        $hiddenBy,
                        $comment->id
                    )
                );
            }
            $this->failOn($updated, $table, 'change the visibility of a comment in');
            $this->countVisibility($comment, $visible ? 1 : -1);

            $updated = $this->findById($comment->id);
            if (null === $updated) {
                throw new RowNotFound('Comment not found');
            }
            if (null !== $changed) {
                $changed($updated);
            }

            return $updated;
        };

        return $this->transaction->run($change);
    }

    /**
     * A moderator's hide or its author's delete of a pending comment, inside setVisible()'s transaction and row lock:
     * only the origin changes, from pending to `$origin`. Nothing is counted; it never was.
     *
     * @throws RowNotFound
     * @throws DatabaseError
     */
    private function reject(CommentRecord $comment, string $origin): CommentRecord
    {
        $table = $this->table(TableRegistry::COMMENTS);
        $wpdb = $this->db;
        $updated = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET hidden_by = %s WHERE _id = %s',
                $table,
                $origin,
                $comment->id
            )
        );
        $this->failOn($updated, $table, 'reject a pending comment in');
        $rejected = $this->findById($comment->id);
        if (null === $rejected) {
            throw new RowNotFound('Comment not found');
        }

        return $rejected;
    }

    /**
     * Applies a visibility change to the counters that count visible comments (§12.3).
     *
     * @throws DatabaseError
     */
    private function countVisibility(CommentRecord $comment, int $delta): void
    {
        $this->counters->add(TableRegistry::POSTS, 'commentCount', $comment->post, $delta);
        $this->counters->add(TableRegistry::PROFILES, 'commentsCount', $comment->profileId, $delta);
        if (null !== $comment->parent) {
            $this->counters->add(TableRegistry::COMMENTS, 'repliesCount', $comment->parent, $delta);
        }
    }

    /**
     * The `_id` bound of a page: the given cursor, or one that admits every row.
     */
    private function cursor(?string $afterId, bool $newestFirst): string
    {
        if (null !== $afterId) {
            return Guard::objectId($afterId);
        }

        return $newestFirst ? self::AFTER_LAST_ID : '';
    }

    /**
     * Current time as a stored date.
     */
    private function now(): string
    {
        return SqlDateTime::fromMilliseconds($this->clock->milliseconds());
    }

    /**
     * The `toxicity_scores` column: the scores as a JSON object, or NULL.
     *
     * @param array<string, float>|null $scores
     */
    private static function encodeScores(?array $scores): ?string
    {
        if (null === $scores) {
            return null;
        }
        $encoded = wp_json_encode((object) $scores);

        return false === $encoded ? null : $encoded;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<CommentRecord>
     */
    private static function records(array $rows): array
    {
        return array_map(static fn (array $row): CommentRecord => CommentRecord::fromRow($row), $rows);
    }
}
// phpcs:enable
