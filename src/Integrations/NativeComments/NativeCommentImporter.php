<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\NativeComments;

use Closure;
use Quelora\Comments\Domain\Comments\HotScore;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Domain\Posts\PostProvisioner;
use Quelora\Comments\Domain\Posts\WordPressPosts;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Imports\CommentImportRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;

/**
 * Imports native WordPress comments into Quelora (stage 4.8), one batch at a time.
 *
 * What is imported: approved comments (`comment_approved = 1`) of type `comment` (or the empty type of WordPress
 * before 5.5) on published posts of the enabled post types. Pending, spam and trashed comments, pingbacks,
 * trackbacks and other plugins' types are not. The native comments are only read, never changed.
 *
 * How:
 * - Text: plain text (NativeText); a comment with no text left is recorded as skipped. Dates: `comment_date_gmt`,
 *   and an `_id` carrying that time, so threads sorted by `_id` stay chronological. Language: the site's (D13).
 * - Author: the member's profile, or the guests' placeholder (CommentAuthors).
 * - Threads: `comment_parent` becomes `parent`, and `root` the parent's root. A parent that is not imported (pending,
 *   spam, trashed, without text, deleted, or on another post) is replaced by its nearest imported ancestor, so an
 *   approved reply stays in its thread; with none, the reply becomes a top-level comment. A parent with a higher id
 *   than its reply (comments moved by other tools) is imported first.
 * - Counters: each comment is stored with CommentRepository::insert(), which counts it (post `commentCount`, author
 *   `commentsCount`, parent `repliesCount`) in its transaction, so counters keep matching the recount formulas
 *   (specs/data-model.md §12.3) without a separate recount. No activity or e-mail is created: this is history.
 * - Idempotency: the comment, its counters and its row in the import map are one transaction; the map's primary key
 *   on the source id refuses a second import, even by a run going on at the same time. A failure part-way through a
 *   batch keeps what was committed, and the next run starts after it.
 * - Caches: the versions of the posts and profiles a batch changed are bumped (decision D70), even when it fails.
 */
final class NativeCommentImporter
{
    /**
     * Native comments read per batch.
     */
    public const BATCH = 100;

    /**
     * Unimported ancestors imported ahead of a reply, at most; deeper ones (only after broken edits) are walked past.
     */
    private const MAX_AHEAD = 50;

    /** @var Closure(): string */
    private Closure $language;

    /**
     * Quelora posts of the batch by WordPress post id; null for a post that takes no comments.
     *
     * @var array<int, PostRecord|null>
     */
    private array $posts = [];

    /**
     * Native comments being imported, by id: an ancestor among them is part of a cycle and is walked past.
     *
     * @var array<int, true>
     */
    private array $importing = [];

    /** @var array<string, true> Post `_id`s whose cached reads the batch changed. */
    private array $touchedPosts = [];

    /** @var array<string, true> Profile `_id`s whose cached reads the batch changed. */
    private array $touchedProfiles = [];

    private int $imported = 0;

    private int $skipped = 0;

    /**
     * @param NativeComments          $source      The native comments.
     * @param CommentImportRepository $map         Which native comments were handled.
     * @param CommentRepository       $comments    Quelora comments and their counters.
     * @param PostRepository          $quelora     Quelora posts.
     * @param PostProvisioner         $provisioner Creates the Quelora post of a post the backfill has not reached.
     * @param WordPressPosts          $wordPress   WordPress posts.
     * @param EnabledPostTypes        $types       Post types that take comments, read for each batch.
     * @param CommentAuthors          $authors     The profile of each comment's author.
     * @param NativeText              $text        The plain text of a comment.
     * @param Transaction             $transaction One transaction per imported comment.
     * @param CacheService            $cache       Versions to bump.
     * @param ObjectIdGenerator       $ids         Comment ids, at each comment's creation time.
     * @param Closure(): string       $language    The language of an imported comment (decision D13).
     */
    public function __construct(
        private NativeComments $source,
        private CommentImportRepository $map,
        private CommentRepository $comments,
        private PostRepository $quelora,
        private PostProvisioner $provisioner,
        private WordPressPosts $wordPress,
        private EnabledPostTypes $types,
        private CommentAuthors $authors,
        private NativeText $text,
        private Transaction $transaction,
        private CacheService $cache,
        private ObjectIdGenerator $ids,
        Closure $language
    ) {
        $this->language = $language;
    }

    /**
     * Imports up to `$limit` comments the map does not hold yet, after the native comment id `$afterId`.
     *
     * @throws DatabaseError
     * @throws DuplicateRow When a new member profile's handle still collides after its retries.
     */
    public function batch(int $afterId, int $limit = self::BATCH): ImportBatch
    {
        $this->posts = [];
        $this->importing = [];
        $this->authors->forget();
        $this->imported = 0;
        $this->skipped = 0;
        $pending = $this->source->pending($afterId, $this->types->all(), $limit);
        $last = $afterId;
        try {
            foreach ($pending as $comment) {
                $this->import($comment, 0);
                $last = $comment->id;
            }
        } finally {
            $this->bumpCaches();
        }

        return new ImportBatch($last, $this->imported, $this->skipped, count($pending) >= $limit);
    }

    /**
     * Imports one native comment, unless it was handled already; returns the Quelora comment's id, or null when the
     * comment is not imported (skipped, or on a post that takes no comments).
     *
     * @param int $ahead How many unimported ancestors are being imported ahead of a reply.
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    private function import(NativeComment $comment, int $ahead): ?string
    {
        $handled = $this->map->find($comment->id);
        if (null !== $handled) {
            return $handled->commentId;
        }
        $post = $this->post($comment->postId);
        if (null === $post) {
            return null;
        }
        $text = $this->text->plain($comment->content);
        if ('' === $text) {
            $this->skip($comment);

            return null;
        }

        $this->importing[$comment->id] = true;
        try {
            $parent = $this->parent($comment, $post, $ahead);
        } finally {
            unset($this->importing[$comment->id]);
        }
        $author = $this->authors->of($comment->userId);
        $id = $this->ids->generateAt(intdiv($comment->createdMs, 1000));
        $created = SqlDateTime::fromMilliseconds($comment->createdMs);
        $record = new CommentRecord(
            id: $id,
            post: $post->id,
            entity: $post->entity,
            profileId: $author->id,
            author: $author->author,
            text: $text,
            createdAt: $created,
            updatedAt: $created,
            parent: $parent?->id,
            // A reply joins its parent's thread: the parent's `root` as stored, as for a reply made in the widget.
            root: null === $parent ? $id : $parent->root,
            language: ($this->language)(),
            trustSnapshotLevel: max(0, $author->trustLevel),
            trustSnapshotInitialScore: $author->trustScore,
            rankingScore: HotScore::initial($author->trustScore)
        );
        try {
            $this->transaction->run(function () use ($comment, $record): void {
                // The map row first: a second import of the comment stops here and rolls back.
                $this->map->record($comment->id, $record->id);
                $this->comments->insert($record);
            });
        } catch (DuplicateRow $duplicate) {
            $winner = $this->map->find($comment->id);
            if (null === $winner) {
                throw $duplicate;
            }

            return $winner->commentId;
        }
        ++$this->imported;
        $this->touchedPosts[$post->id] = true;
        $this->touchedProfiles[$author->id] = true;

        return $id;
    }

    /**
     * The Quelora comment a reply hangs from: its native parent once imported, else the nearest imported ancestor on
     * the same post; null for a top-level comment.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    private function parent(NativeComment $comment, PostRecord $post, int $ahead): ?CommentRecord
    {
        $seen = [$comment->id => true];
        $parentId = $comment->parentId;
        while ($parentId > 0 && !isset($seen[$parentId])) {
            $seen[$parentId] = true;
            $ancestor = $this->source->find($parentId);
            if (null === $ancestor) {
                // Deleted from WordPress: the reply becomes a top-level comment.
                return null;
            }
            if ($ancestor->postId === $comment->postId && $ancestor->importable()) {
                $id = $this->ancestorId($ancestor, $ahead);
                $parent = null === $id ? null : $this->comments->findById($id);
                if (null !== $parent && $parent->post === $post->id) {
                    return $parent;
                }
            }
            $parentId = $ancestor->parentId;
        }

        return null;
    }

    /**
     * The Quelora id of an importable ancestor: imported already, or imported now ahead of its reply.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    private function ancestorId(NativeComment $ancestor, int $ahead): ?string
    {
        if (isset($this->importing[$ancestor->id]) || $ahead >= self::MAX_AHEAD) {
            return $this->map->find($ancestor->id)?->commentId;
        }

        return $this->import($ancestor, $ahead + 1);
    }

    /**
     * Records a comment with no text left, so later runs do not read it again.
     *
     * @throws DatabaseError
     */
    private function skip(NativeComment $comment): void
    {
        try {
            $this->map->record($comment->id, null);
            ++$this->skipped;
        } catch (DuplicateRow) {
            // Another run recorded it first.
        }
    }

    /**
     * The Quelora post of a WordPress post: the stored one, or a new one when the backfill has not reached a post
     * that takes comments; null when it takes none.
     *
     * @throws DatabaseError
     */
    private function post(int $wpPostId): ?PostRecord
    {
        if (array_key_exists($wpPostId, $this->posts)) {
            return $this->posts[$wpPostId];
        }
        $post = $this->quelora->findByEntity(EntityId::fromPostId($wpPostId));
        if (null === $post) {
            $wpPost = $this->wordPress->find($wpPostId);
            $post = null === $wpPost ? null : $this->provisioner->ensureForWpPost($wpPost);
        }

        return $this->posts[$wpPostId] = $post;
    }

    /**
     * Bumps the cache versions of what the batch changed.
     */
    private function bumpCaches(): void
    {
        foreach (array_keys($this->touchedPosts) as $postId) {
            $this->cache->bump(CacheService::post($postId));
        }
        foreach (array_keys($this->touchedProfiles) as $profileId) {
            $this->cache->bump(CacheService::profile($profileId));
        }
        if ([] !== $this->touchedPosts || [] !== $this->touchedProfiles) {
            $this->cache->bump(CacheService::blocks());
        }
        $this->touchedPosts = [];
        $this->touchedProfiles = [];
    }
}
