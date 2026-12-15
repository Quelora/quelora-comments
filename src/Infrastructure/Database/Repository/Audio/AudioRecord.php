<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Audio;

use Quelora\Comments\Infrastructure\Database\Repository\Row;

/**
 * One row of `quelora_comment_audios`: a comment's recording (plan specs/audio-comments.md §7).
 *
 * @immutable
 */
final class AudioRecord
{
    /**
     * @param string $id        `_id`.
     * @param string $commentId The comment the recording belongs to.
     * @param string $audioData The recording, base64 without a `data:` prefix.
     * @param string $audioHash The seal it was checked against, SHA-1 in lowercase hex.
     * @param int    $bytes     The decoded size.
     * @param string $createdAt SQL datetime.
     */
    public function __construct(
        public string $id,
        public string $commentId,
        public string $audioData,
        public string $audioHash,
        public int $bytes,
        public string $createdAt
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::string($row, '_id'),
            Row::string($row, 'comment_id'),
            Row::string($row, 'audioData'),
            Row::string($row, 'audioHash'),
            Row::int($row, 'bytes'),
            Row::string($row, 'created_at')
        );
    }
}
