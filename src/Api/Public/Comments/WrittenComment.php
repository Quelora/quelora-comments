<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Comments;

use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Http\ApiDate;

/**
 * The comment object of the create, reply and edit answers (`formatComment` with profile variant G,
 * specs/public-api.md §4.0): the author's `getProfile` shape, and `authorLiked` always false, as the original sent.
 */
final class WrittenComment
{
    /**
     * `settings.privacy.showActivity` values that make variant G's `visibility` private; anything else is public.
     */
    private const PRIVATE_ACTIVITY = 'onlyme';

    /**
     * One comment.
     *
     * @param bool $counters Whether `likes` and `repliesCount` are sent: the original's new documents had no
     *                       counters yet (create, reply), its saved ones did (edit).
     * @return array<string, mixed>
     */
    public static function format(CommentRecord $comment, ProfileRecord $profile, bool $counters): array
    {
        $edited = $comment->createdAt < $comment->updatedAt;
        $formatted = [
            '_id' => $comment->id,
            'profile' => self::profile($profile),
            'author' => $profile->author,
            'text' => $comment->text,
            'language' => $comment->language,
            'timestamp' => ApiDate::fromSql($edited ? $comment->updatedAt : $comment->createdAt),
        ];
        if ($counters) {
            $formatted['likes'] = $comment->likesCount;
        }
        $formatted['authorLiked'] = false;
        if ($counters) {
            $formatted['repliesCount'] = $comment->repliesCount;
        }

        return $formatted + [
            'isEdited' => $edited,
            'root' => $comment->root,
            'visible' => $comment->visible,
            'hasAudio' => $comment->hasAudio,
            'rankingScore' => $comment->rankingScore,
        ];
    }

    /**
     * Profile variant G (`profileService.getProfile` without options). Fields the profile does not have are left
     * out, as Mongo's projection did; gamification and follow fields are the community build's constants.
     *
     * @return array<string, mixed>
     */
    public static function profile(ProfileRecord $profile): array
    {
        $optional = [
            'given_name' => $profile->givenName,
            'family_name' => $profile->familyName,
        ];
        $formatted = ['_id' => $profile->id, 'author' => $profile->author]
            + array_filter($optional, static fn (?string $value): bool => null !== $value)
            + ['name' => $profile->name];
        $media = ['picture' => $profile->picture, 'background' => $profile->background, 'locale' => $profile->locale];

        return $formatted + array_filter($media, static fn (?string $value): bool => null !== $value) + [
            'trust' => [
                'score' => $profile->trustScore,
                'level' => $profile->trustLevel,
                'last_calc' => ApiDate::fromSql($profile->trustLastCalc),
            ],
            'created_at' => ApiDate::fromSql($profile->createdAt),
            'updated_at' => ApiDate::fromSql($profile->updatedAt),
            'visibility' => self::PRIVATE_ACTIVITY === $profile->settings->privacyShowActivity ? 'private' : 'public',
            'followerApproval' => $profile->settings->privacyFollowerApproval,
            'isFollowing' => false,
            'isFollowRequestSent' => false,
            'avatarFrameUrl' => null,
            'avatarFrameType' => null,
            'levelName' => null,
            'levelOrder' => null,
        ];
    }
}
