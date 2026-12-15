<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation;

/**
 * A moderation verdict: whether the text may be published, and the reason shown to the author when it may not.
 *
 * @immutable
 */
final class ModerationVerdict
{
    /**
     * @param bool   $approved Whether the text may be published.
     * @param string $reason   The provider's reason for a rejection, shown to the author as the original did.
     */
    public function __construct(public bool $approved, public string $reason = '')
    {
    }
}
