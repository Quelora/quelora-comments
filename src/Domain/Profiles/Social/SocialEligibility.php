<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles\Social;

use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;

/**
 * Who may show social accounts, and who sees WhatsApp (plan specs/social-accounts.md §3.2, §5): the administrator's
 * rule, and WhatsApp's own audience on top of the profile's privacy.
 */
final class SocialEligibility
{
    /**
     * Whether the owner qualifies under the rule: `everyone`; `level`, a current level whose order is at least
     * `$minLevel` (a member without a level, and every member while gamification is off, does not qualify);
     * `comments`, at least `$minComments` approved comments.
     *
     * @param int|null $levelOrder The owner's level order (the profile's `levelOrder`), null without one.
     */
    public static function qualifies(
        string $rule,
        int $minLevel,
        int $minComments,
        ProfileRecord $owner,
        ?int $levelOrder
    ): bool {
        return match ($rule) {
            'level' => null !== $levelOrder && $levelOrder >= $minLevel,
            'comments' => $owner->commentsCount >= $minComments,
            default => true,
        };
    }

    /**
     * Whether WhatsApp's own audience lets the viewer see it (the profile's privacy applies too).
     */
    public static function audienceAllows(string $audience, bool $viewerFollows): bool
    {
        return match ($audience) {
            'everyone' => true,
            'followers' => $viewerFollows,
            default => false,
        };
    }
}
