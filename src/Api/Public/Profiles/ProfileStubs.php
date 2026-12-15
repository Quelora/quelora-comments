<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Profiles;

use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;

/**
 * The short profile shapes of the profile lists (specs/public-api.md §6, "List item shapes"). Optional fields a
 * profile does not have are left out, as Mongo's projection did. The e-mail address is never part of any of them.
 *
 * The relation flags (`isFollowing`, `isFollower`, `isFollowRequestSent`) are relative to the viewer. They are built
 * false here, so the shapes can be cached for every viewer, and FollowRelations::withFlags() sets them for the
 * viewer (decision D89).
 */
final class ProfileStubs
{
    /**
     * The original's `getSafeAuthor` value for an author it could not resolve. Posts have no author, so every post
     * object of a share or bookmark carries it (recorded in the fixtures).
     */
    public const UNKNOWN = [
        'author' => 'unknown',
        'name' => 'Unknown User',
        'picture' => '',
        'given_name' => 'Unknown',
        'family_name' => '',
    ];

    /**
     * AuthorStub and BlockedItem: `{_id, author, name, picture?, given_name?, family_name?}`.
     *
     * @return array<string, mixed>
     */
    public static function stub(ProfileRecord $profile): array
    {
        $optional = [
            'picture' => $profile->picture,
            'given_name' => $profile->givenName,
            'family_name' => $profile->familyName,
        ];

        return ['_id' => $profile->id, 'author' => $profile->author, 'name' => $profile->name]
            + array_filter($optional, static fn (?string $value): bool => null !== $value);
    }

    /**
     * AuthorStub with the viewer's relation flags (activity items).
     *
     * @return array<string, mixed>
     */
    public static function related(ProfileRecord $profile): array
    {
        return self::stub($profile) + self::flags();
    }

    /**
     * PageRelItem (`GET /profile/{author}/search?type=follower|followed`, and the `followers` and `following` of a
     * profile): the stub, the relation row's `_id` as `rel_id`, then the flags.
     *
     * @return array<string, mixed>
     */
    public static function pageRelated(ProfileRecord $profile, string $relId): array
    {
        return self::stub($profile) + ['rel_id' => $relId] + self::flags();
    }

    /**
     * AccountItem (`GET /profile/search-followers`): the stub with `followersCount` and the flags.
     *
     * @return array<string, mixed>
     */
    public static function account(ProfileRecord $profile): array
    {
        return self::stub($profile) + ['followersCount' => $profile->followersCount] + self::flags();
    }

    /**
     * The flags before FollowRelations::withFlags() sets them: all false.
     *
     * @return array{isFollowing: false, isFollower: false, isFollowRequestSent: false}
     */
    public static function flags(): array
    {
        return ['isFollowing' => false, 'isFollower' => false, 'isFollowRequestSent' => false];
    }
}
