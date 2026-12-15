<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles;

use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\Events\DomainEvents;
use Quelora\Comments\Extensions\Events\EventMember;
use Quelora\Comments\Infrastructure\Database\HookGuard;

/**
 * Callbacks that follow WordPress account changes (Plugin registers them): `profile_update` refreshes the profile's
 * identity fields, `deleted_user` soft-deletes and anonymizes it and removes its relations (decision D107). Profiles
 * are created elsewhere, on first interaction (ProfileProvisioner).
 */
final class ProfileHooks
{
    /**
     * @param WordPressUsers           $users     Reads accounts.
     * @param ProfileSync              $sync      Identity refresh.
     * @param ProfileEraser            $eraser    Deletion.
     * @param ProfileRelationsEraseJob $relations Removal of the deleted profile's relations.
     * @param HookGuard                $guard     Keeps storage errors from breaking the WordPress action.
     * @param DomainEvents|null        $events    The extensions' domain events (ACCOUNT_DELETED); null for none.
     */
    public function __construct(
        private WordPressUsers $users,
        private ProfileSync $sync,
        private ProfileEraser $eraser,
        private ProfileRelationsEraseJob $relations,
        private HookGuard $guard,
        private ?DomainEvents $events = null
    ) {
    }

    /**
     * `profile_update`: fired after the account and its meta were saved.
     *
     * @param int|string $userId Id of the updated user (WordPress passes an int).
     */
    public function onProfileUpdate(int|string $userId): void
    {
        if ($this->guard->otherSite()) {
            return;
        }
        $identity = $this->users->identity((int) $userId);
        if (null === $identity) {
            return;
        }
        $this->guard->run('profile_update', fn () => $this->sync->update($identity));
    }

    /**
     * `deleted_user`: fired after the account was deleted. On multisite the same action follows the removal of a
     * member from one site, which keeps the account: the profile is then left alone.
     *
     * Once the profile is anonymized its relations go too (decision D107): a first batch here, the rest in the job
     * queue. The comments stay, under the anonymized profile (decision D87). The extensions hear of it
     * (DomainEvent::ACCOUNT_DELETED) before the relations go.
     *
     * @param int|string $userId Id of the deleted user (WordPress passes an int).
     */
    public function onDeletedUser(int|string $userId): void
    {
        $userId = (int) $userId;
        if ($this->guard->otherSite() || $this->users->exists($userId)) {
            return;
        }
        $this->guard->run('deleted_user', function () use ($userId): void {
            $profile = $this->eraser->eraseForDeletedUser($userId);
            if (null === $profile) {
                return;
            }
            // The profile is already anonymized and unlinked: the event names the account that was deleted.
            $deleted = new EventMember($profile->id, $profile->isBanned, $userId);
            $this->events?->raise(
                DomainEvent::ACCOUNT_DELETED,
                static fn (string $id, string $at): DomainEvent => new DomainEvent(
                    $id,
                    DomainEvent::ACCOUNT_DELETED,
                    $at,
                    target: $deleted
                )
            );
            $this->relations->start($profile);
        });
    }
}
