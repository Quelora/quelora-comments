<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Notifications;

use Quelora\Comments\Domain\Posts\WordPressPosts;
use Quelora\Comments\Domain\Profiles\ProfileProvisioner;
use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Domain\Profiles\WordPressUsers;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Blocks\BlockRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;

/**
 * The profiles an activity about an actor's comment, reply or like is addressed to (specs/services.md §14.4).
 *
 * Nobody is notified of their own action, a deleted profile is notified of nothing, and a member who blocked the
 * actor hears nothing from them (specs/services.md §9.3, porting notes).
 */
final class Recipients
{
    /**
     * @param ProfileRepository  $profiles    Profiles by id and handle.
     * @param BlockRepository    $blocks      Who blocked whom.
     * @param WordPressPosts     $posts       The WordPress posts, for their authors.
     * @param WordPressUsers     $users       The WordPress accounts.
     * @param UserProfiles       $owners      The profile of an account.
     * @param ProfileProvisioner $provisioner Creates the profile of a post author who never interacted.
     */
    public function __construct(
        private ProfileRepository $profiles,
        private BlockRepository $blocks,
        private WordPressPosts $posts,
        private WordPressUsers $users,
        private UserProfiles $owners,
        private ProfileProvisioner $provisioner
    ) {
    }

    /**
     * The profile of a comment's author, when it may be notified of the actor's action.
     *
     * @throws DatabaseError
     */
    public function author(string $profileId, ProfileRecord $actor): ?ProfileRecord
    {
        return $this->accepted($this->profiles->findById($profileId), $actor);
    }

    /**
     * The profile of the WordPress author of the post (decision D67), when it may be notified. An author who never
     * interacted gets a profile now: the activity needs one, and it is what their first visit would create.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    public function postAuthor(PostRecord $post, ProfileRecord $actor): ?ProfileRecord
    {
        $wpPost = null === $post->wpPostId ? null : $this->posts->find($post->wpPostId);
        $userId = null === $wpPost ? 0 : (int) $wpPost->post_author;
        if ($userId <= 0) {
            return null;
        }
        $profile = $this->owners->find($userId);
        if (null === $profile) {
            $identity = $this->users->identity($userId);
            $profile = null === $identity ? null : $this->provisioner->ensure($identity);
        }

        return $this->accepted($profile, $actor);
    }

    /**
     * The profiles mentioned in a text that may be notified, without those in `$skip` (already notified of the same
     * comment in another way).
     *
     * @param list<string> $skip Profile ids.
     * @return list<ProfileRecord>
     * @throws DatabaseError
     */
    public function mentioned(string $text, ProfileRecord $actor, array $skip): array
    {
        $found = [];
        foreach (Mentions::names($text) as $name) {
            $profile = $this->accepted($this->profiles->findByName($name), $actor);
            if (null !== $profile && !in_array($profile->id, $skip, true) && !isset($found[$profile->id])) {
                $found[$profile->id] = $profile;
            }
        }

        return array_values($found);
    }

    /**
     * The profile when it may be notified of the actor's action, otherwise null.
     *
     * @throws DatabaseError
     */
    private function accepted(?ProfileRecord $recipient, ProfileRecord $actor): ?ProfileRecord
    {
        if (null === $recipient || $recipient->id === $actor->id || $recipient->isDeleted) {
            return null;
        }

        return $this->blocks->isBlocked($recipient->id, $actor->id) ? null : $recipient;
    }
}
