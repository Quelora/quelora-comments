<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation;

use Closure;
use Quelora\Comments\Domain\Identity\AuthenticatedUser;
use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Infrastructure\Database\DatabaseError;

/**
 * Who may moderate from the thread (specs/frontend-moderation.md §2, §3): the site offers it (the switch of §3.1:
 * always while AI moderation is off, else the administrator's setting), the reader's WordPress user has
 * `moderate_comments` on this site (decision D47), and the reader's own profile is not banned.
 *
 * Everything is read on each call, from the settings, WordPress and the profile row, never from the token or the
 * request: a moderator who is demoted or banned is refused on the next request (§2).
 */
final class ThreadModerators
{
    /** @var Closure(): bool */
    private Closure $switchOn;

    /** @var Closure(int): bool */
    private Closure $canModerate;

    /**
     * @param Closure(): bool    $switchOn    The effective switch: ModerationSettings::threadModerationOn().
     * @param UserProfiles       $profiles    The reader's profile, for their own ban.
     * @param Closure(int): bool $canModerate Whether a WordPress user has `moderate_comments` on this site.
     */
    public function __construct(Closure $switchOn, private UserProfiles $profiles, Closure $canModerate)
    {
        $this->switchOn = $switchOn;
        $this->canModerate = $canModerate;
    }

    /**
     * Whether the site offers moderation from the thread (the `/config` key `moderation.frontend`).
     */
    public function enabled(): bool
    {
        return ($this->switchOn)();
    }

    /**
     * Whether this reader may moderate from the thread now.
     *
     * @throws DatabaseError
     */
    public function allows(?AuthenticatedUser $user): bool
    {
        if (null === $user || !$this->enabled() || !($this->canModerate)($user->userId)) {
            return false;
        }
        $profile = $this->profiles->find($user->userId);

        return null === $profile || !$profile->isBanned;
    }
}
