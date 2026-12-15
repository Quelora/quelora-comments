<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Likes;

/**
 * Outcome of a like toggle: what the API answers (`liked`, and the target's `likesCount` after the update).
 *
 * @immutable
 */
final class LikeToggle
{
    /**
     * @param bool        $liked      Whether the profile likes the target now.
     * @param int|null    $likesCount The target's counter after the change; null when the target does not exist.
     * @param string|null $likeId     The like row stored or removed; null when a concurrent request did the change.
     */
    public function __construct(public bool $liked, public ?int $likesCount, public ?string $likeId = null)
    {
    }
}
