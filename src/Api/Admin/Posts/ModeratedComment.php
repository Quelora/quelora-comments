<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Posts;

use Quelora\Comments\Api\Public\Posts\CommentPresenter;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Http\ApiDate;
use stdClass;

/**
 * A comment as the moderation view lists it (specs/admin-api.md P6): the original's `formatComment`, which the public
 * lists use too (CommentPresenter), with the author's profile in the admin projection `author, name, given_name,
 * family_name, picture, locale, created_at`. `authorLiked` is always false here.
 *
 * Texts are returned as stored: the admin app prints them as text (specs/admin-ui-porting.md C2).
 */
final class ModeratedComment
{
    /**
     * @return array<string, mixed>
     */
    public static function format(CommentRecord $comment, ?ProfileRecord $profile): array
    {
        $formatted = CommentPresenter::comment($comment, $profile);
        $formatted['profile'] = null === $profile ? new stdClass() : self::profile($profile);

        return $formatted;
    }

    /**
     * The profile projection; fields the profile does not have are left out, as Mongo's projection did.
     *
     * @return array<string, string>
     */
    private static function profile(ProfileRecord $profile): array
    {
        $optional = [
            'given_name' => $profile->givenName,
            'family_name' => $profile->familyName,
            'picture' => $profile->picture,
            'locale' => $profile->locale,
        ];

        return ['_id' => $profile->id, 'author' => $profile->author, 'name' => $profile->name]
            + array_filter($optional, static fn (?string $value): bool => null !== $value)
            + ['created_at' => ApiDate::fromSql($profile->createdAt)];
    }
}
