<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Privacy;

use Quelora\Comments\Domain\Profiles\ImageStore;
use Quelora\Comments\Domain\Profiles\UniqueNameGenerator;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileSettings;
use Quelora\Comments\Infrastructure\Id\AuthorId;

/**
 * The last step of a member's personal-data erasure: the profile row stays as a placeholder that holds nothing about
 * the person, so the comments, reports and counters that reference its `_id` stay consistent.
 *
 * Names, e-mail, images and locale are cleared, the handle (derived from the e-mail address) is replaced by a
 * generated `user` handle, the settings return to their defaults with every notification off, and the profile is
 * marked deleted. Its `author`, the hash of the account id, becomes AuthorId::erased(): nothing left points to the
 * account. Without a link the account starts with a new profile if it comes back.
 *
 * A banned member keeps the link to the account (`wp_user_id`), and only that: otherwise erasing one's data would
 * lift a ban. The link is reported to the administrator as retained.
 */
final class ProfileAnonymizer
{
    /**
     * Updates retried after a `name` collision, as for inserts.
     */
    private const NAME_RETRIES = 3;

    /**
     * @param ProfileRepository   $profiles Profile storage.
     * @param UniqueNameGenerator $names    The original handle generator.
     * @param ImageStore          $images   The member's uploaded images.
     * @param CacheService        $cache    Versions to bump.
     */
    public function __construct(
        private ProfileRepository $profiles,
        private UniqueNameGenerator $names,
        private ImageStore $images,
        private CacheService $cache
    ) {
    }

    /**
     * Anonymizes the profile unless it already is; returns whether it changed.
     *
     * @param int $userId The account the profile belonged to.
     * @throws DuplicateRow  When the replacement handle still collides after the retries.
     * @throws DatabaseError
     */
    public function anonymize(ProfileRecord $profile, int $userId): bool
    {
        if (self::isAnonymous($profile)) {
            return false;
        }
        $author = AuthorId::erased($profile->id);
        $link = self::keepsLink($profile) ? $userId : null;
        // Notifications off, like the guests' placeholder: nobody is behind the profile any more.
        $settings = new ProfileSettings(
            notificationsWeb: false,
            notificationsEmail: false,
            notificationsPush: false,
            notificationsNewFollowers: false,
            notificationsPostLikes: false,
            notificationsComments: false,
            notificationsNewPost: false
        );
        for ($attempt = 0;; $attempt++) {
            try {
                $this->profiles->anonymize($profile->id, $this->names->generate(null, null), $author, $link, $settings);
                break;
            } catch (DuplicateRow $duplicate) {
                if ('name' !== $duplicate->key() || $attempt >= self::NAME_RETRIES) {
                    throw $duplicate;
                }
            }
        }
        // Only files of the plugin's upload folders are deleted; an avatar of the account is not the member's file.
        $this->images->delete($profile->picture, 'picture');
        $this->images->delete($profile->background, 'background');
        $this->cache->bump(CacheService::profile($profile->id));
        $this->cache->bump(CacheService::blocks());

        return true;
    }

    /**
     * Whether erasing the profile keeps its link to the account: only to keep a ban in force.
     */
    public static function keepsLink(ProfileRecord $profile): bool
    {
        return $profile->isBanned;
    }

    /**
     * Whether the profile was anonymized and holds no identifying field again.
     */
    private static function isAnonymous(ProfileRecord $profile): bool
    {
        return AuthorId::erased($profile->id) === $profile->author
            && $profile->isDeleted
            && null === $profile->givenName
            && null === $profile->familyName
            && null === $profile->email
            && null === $profile->picture
            && null === $profile->background
            && null === $profile->locale;
    }
}
