<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Comments\Audio;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Audio\AudioRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;

/**
 * Stores and removes a comment's recording together with its `hasAudio` flag (plan specs/audio-comments.md §9). The
 * callers run these inside the transaction of the change that causes them: the comment's creation, its author's
 * delete, a moderator's rejection of a held comment, a personal data erasure.
 */
final class CommentAudios
{
    /**
     * @param AudioRepository   $audios   The recordings.
     * @param CommentRepository $comments The comments' `hasAudio`.
     */
    public function __construct(private AudioRepository $audios, private CommentRepository $comments)
    {
    }

    /**
     * Stores the recording of a comment that was just inserted with `hasAudio`.
     *
     * @throws DuplicateRow
     * @throws DatabaseError
     */
    public function store(string $commentId, AudioClip $clip): void
    {
        $this->audios->insert($commentId, $clip->base64, $clip->seal, $clip->bytes);
    }

    /**
     * How many of the member's audio comments wait for a moderator.
     *
     * @throws DatabaseError
     */
    public function heldOf(string $profileId): int
    {
        return $this->audios->heldOfProfile($profileId);
    }

    /**
     * Deletes a comment's recording and clears its `hasAudio`; nothing happens to a comment without one.
     *
     * @throws DatabaseError
     */
    public function discard(string $commentId): void
    {
        $this->audios->delete($commentId);
        $this->comments->clearAudio($commentId);
    }
}
