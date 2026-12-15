<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Comments;

/**
 * Why a comment write was refused: the status and the message the original answered (shape A,
 * `{"message": "..."}`). Most pipeline refusals are a 500, as the original's thrown errors were.
 *
 * @immutable
 */
final class Refusal
{
    /**
     * @param int    $status  HTTP status.
     * @param string $message The original's message, which the widget's translations match.
     */
    public function __construct(public int $status, public string $message)
    {
    }
}
