<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Notices;

use Closure;

/**
 * What each user of the admin app has dismissed or seen, kept per user and per site (a user option: the site's table
 * prefix is part of the meta key, so on a network each site keeps its own), for the app shell's notice slot (task 5.9):
 *
 * - `cloud-promotion`: the one line about Quelora Cloud on the plugin's Dashboard tab (decision D101). Dismissed for
 *   good.
 * - `whats-new`: the "What's new" notice of a plugin update (decision D102). The user's last seen version is kept; the
 *   notice shows while it is older than the running version. A user without one (a new install, a new user) starts at
 *   the running version when the app first opens for them, so nothing is announced that they never had before.
 * - `review`: one line on the Dashboard tab that asks for a review in the WordPress.org directory. It waits until the
 *   user has had the app for REVIEW_AFTER seconds and the site has comments of its own (`$inUse`). Dismissed for good,
 *   by its close button or by its link.
 *
 * Nothing here is shown outside the plugin's own screen: no `admin_notices`, no WordPress Dashboard widget.
 */
final class UserNotices
{
    /** The user option's name (prefixed with the site's table prefix by WordPress). */
    public const OPTION = 'quelora_comments_notices';

    public const PROMOTION = 'cloud-promotion';

    public const WHATS_NEW = 'whats-new';

    public const REVIEW = 'review';

    /** The notices a user can dismiss. */
    public const ALL = [self::PROMOTION, self::WHATS_NEW, self::REVIEW];

    /** Seconds from the first time the user opened the app to the line about a review: two weeks. */
    public const REVIEW_AFTER = 1209600;

    /** Comments and replies a site needs for `$inUse` to hold. */
    public const REVIEW_COMMENTS = 10;

    /** @var (Closure(): bool)|null */
    private ?Closure $inUse;

    /**
     * @param string                 $version The running plugin version.
     * @param (Closure(): bool)|null $inUse   Whether the site's community uses the plugin; asked only when the rest
     *                                        of the review's conditions hold. Null never asks for a review.
     */
    public function __construct(private string $version, ?Closure $inUse = null)
    {
        $this->inUse = $inUse;
    }

    /**
     * What a user has dismissed and seen. With `$remember`, a user who has no last seen version yet gets the running
     * one (the admin app opens for them; nothing is new to them), and the time of that first visit is kept.
     *
     * @return array{
     *     promotionDismissed: bool,
     *     reviewDue: bool,
     *     whatsNew: array{version: string, seen: string|null, unseen: bool}
     * }
     */
    public function forUser(int $userId, bool $remember = false): array
    {
        $stored = $this->stored($userId);
        $seen = is_string($stored['version'] ?? null) ? $stored['version'] : null;
        $since = is_int($stored['since'] ?? null) ? $stored['since'] : null;
        if ((null === $seen || null === $since) && $remember && $userId > 0) {
            $seen ??= $this->version;
            $since ??= time();
            $stored['version'] = $seen;
            $stored['since'] = $since;
            update_user_option($userId, self::OPTION, $stored);
        }

        return [
            'promotionDismissed' => isset($stored['promotion']),
            'reviewDue' => !isset($stored['review'])
                && null !== $since
                && time() - $since >= self::REVIEW_AFTER
                && null !== $this->inUse
                && ($this->inUse)(),
            'whatsNew' => [
                'version' => $this->version,
                'seen' => $seen,
                'unseen' => null !== $seen && version_compare($seen, $this->version, '<'),
            ],
        ];
    }

    /**
     * Dismisses a notice for a user: the promotion and the review for good, "What's new" up to the running version.
     * Returns false for an unknown notice.
     */
    public function dismiss(int $userId, string $notice): bool
    {
        if (!in_array($notice, self::ALL, true) || $userId <= 0) {
            return false;
        }
        $stored = $this->stored($userId);
        if (self::PROMOTION === $notice) {
            $stored['promotion'] = time();
        } elseif (self::REVIEW === $notice) {
            $stored['review'] = time();
        } else {
            $stored['version'] = $this->version;
        }
        update_user_option($userId, self::OPTION, $stored);

        return true;
    }

    /**
     * Deletes every user's notices of the current site (uninstall).
     */
    public static function forgetAll(string $tablePrefix): void
    {
        delete_metadata('user', 0, $tablePrefix . self::OPTION, '', true);
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(int $userId): array
    {
        $value = $userId > 0 ? get_user_option(self::OPTION, $userId) : false;

        return is_array($value) ? $value : [];
    }
}
