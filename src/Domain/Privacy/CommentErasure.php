<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Privacy;

use Closure;
use Quelora\Comments\Domain\Comments\Audio\CommentAudios;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\TranslationRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Privacy\PersonalDataQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\RowNotFound;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Id\AuthorId;

/**
 * Erases the content of a member's comments and replies, keeping the rows so threads stay whole (decision D28).
 *
 * A visible comment is removed as its author's own delete removes it (`hidden_by` author, counters decremented, the
 * §12.3 formulas still hold); one already removed keeps its origin. Then every comment's text becomes the removal
 * placeholder, its `author` the erased profile's new hash (AuthorId::erased(), which also marks it done), its
 * toxicity scores are cleared, and so are its stored translations and its recording (plan specs/audio-comments.md
 * §10). Replies by others stay where they are: a removed
 * comment with visible replies is shown as the placeholder over them.
 */
final class CommentErasure implements ErasureStep
{
    /** @var Closure(): string */
    private Closure $placeholder;

    /**
     * @param PersonalDataQuery     $rows         The member's comments still to erase.
     * @param CommentRepository     $comments     Comment rows and their counters.
     * @param TranslationRepository $translations Stored translations of comments.
     * @param Transaction           $transaction  One transaction per comment.
     * @param CacheService          $cache        The threads to invalidate.
     * @param Closure(): string     $placeholder  The text of a removed comment (D28), stored in place of the text.
     * @param CommentAudios|null    $audios       The recordings of audio comments; null leaves them (tests only).
     */
    public function __construct(
        private PersonalDataQuery $rows,
        private CommentRepository $comments,
        private TranslationRepository $translations,
        private Transaction $transaction,
        private CacheService $cache,
        Closure $placeholder,
        private ?CommentAudios $audios = null
    ) {
        $this->placeholder = $placeholder;
    }

    /**
     * {@inheritDoc}
     *
     * @throws RowNotFound When a comment disappeared meanwhile.
     */
    public function erase(ProfileRecord $profile, int $limit): int
    {
        $author = AuthorId::erased($profile->id);
        $text = ($this->placeholder)();
        $batch = $this->rows->commentsToErase($profile->id, $author, $limit);
        $posts = [];
        foreach ($batch as $comment) {
            $this->transaction->run(function () use ($comment, $author, $text): void {
                // A held comment is withdrawn as well, so it can never be approved with the placeholder.
                if ($comment->visible || $comment->pending()) {
                    $this->comments->deleteByOwner($comment->id);
                }
                $this->comments->eraseContent($comment->id, $text, $author);
                $this->translations->clear($comment->id);
                if ($comment->hasAudio) {
                    $this->audios?->discard($comment->id);
                }
            });
            $posts[$comment->post] = true;
        }
        foreach (array_keys($posts) as $post) {
            $this->cache->bump(CacheService::post((string) $post));
        }
        if ([] !== $posts) {
            $this->cache->bump(CacheService::blocks());
        }

        return count($batch);
    }
}
