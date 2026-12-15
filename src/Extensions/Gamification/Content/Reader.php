<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Content;

/**
 * The member a request of the gamification routes is for: their profile `_id` (null when the token names no profile
 * that can earn) and the language they read gamification texts in (ReaderLanguage).
 *
 * @immutable
 */
final class Reader
{
    /**
     * @param string|null $profileId The profile `_id`; null for no profile, an erased one or one without an account.
     * @param string      $language  A two-letter language of the widget.
     */
    public function __construct(public ?string $profileId, public string $language)
    {
    }
}
