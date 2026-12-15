<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Posts;

use Closure;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Http\ApiDate;
use stdClass;

/**
 * The comment object of the lists (`formatComment` with profile variant L, specs/public-api.md §4.0), for guests:
 * `authorLiked` is false here and ViewerMarks sets it for a signed-in reader outside the cached body.
 *
 * A comment that is no longer visible but still has visible replies is listed as a placeholder (decision D28):
 * `visible` false, no author, and the placeholder text instead of what was written, so removing a comment removes
 * its words but not the thread under it. This holds for an author's delete and a moderator's hide alike for every
 * reader but a moderator in the thread (presentForModerator()).
 */
final class CommentPresenter
{
    /**
     * `settings.privacy.showActivity` → `visibility` of variant L (`getProfilesForComments`).
     */
    private const VISIBILITY = ['everyone' => 'public', 'followers' => 'restricted', 'onlyme' => 'private'];

    /** @var Closure(): string */
    private Closure $placeholder;

    /**
     * @param ProfileRepository $profiles    The authors' profiles.
     * @param Closure(): string $placeholder The text of a removed comment, translated when the list is built.
     */
    public function __construct(private ProfileRepository $profiles, Closure $placeholder)
    {
        $this->placeholder = $placeholder;
    }

    /**
     * The comments formatted with their authors' profiles, read in one query.
     *
     * @param list<CommentRecord> $comments
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    public function present(array $comments): array
    {
        if ([] === $comments) {
            return [];
        }
        $profiles = $this->profiles->findByIds(
            array_map(static fn (CommentRecord $comment): string => $comment->profileId, $comments)
        );

        return array_map(
            fn (CommentRecord $item): array => $item->visible
                ? self::comment($item, $profiles[$item->profileId] ?? null)
                : $this->placeholder($item),
            $comments
        );
    }

    /**
     * The comments as a moderator reads them (specs/frontend-moderation.md §5.1): those a moderator hid and the pending
     * ones keep their author and text, and every comment but an author's deleted placeholder carries
     * `moderation: {state, authorBanned}` (`state` `visible`, `hidden` or `pending`). Never cached with the guest
     * bodies.
     *
     * @param list<CommentRecord> $comments
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    public function presentForModerator(array $comments): array
    {
        if ([] === $comments) {
            return [];
        }
        $profiles = $this->profiles->findByIds(
            array_map(static fn (CommentRecord $comment): string => $comment->profileId, $comments)
        );

        return array_map(
            function (CommentRecord $item) use ($profiles): array {
                $state = self::state($item);
                if (null === $state) {
                    return $this->placeholder($item);
                }
                $profile = $profiles[$item->profileId] ?? null;

                return self::comment($item, $profile) + ['moderation' => [
                    'state' => $state,
                    'authorBanned' => null !== $profile && $profile->isBanned,
                ]];
            },
            $comments
        );
    }

    /**
     * A comment's state for a moderator: `visible`, `hidden` (by a moderator), `pending`, or null for a comment its
     * author deleted, which stays a placeholder (decision D77).
     */
    private static function state(CommentRecord $comment): ?string
    {
        return match (true) {
            $comment->visible => 'visible',
            $comment->hiddenByModerator() => 'hidden',
            $comment->pending() => 'pending',
            default => null,
        };
    }

    /**
     * A removed comment kept for its replies: the comment object without its author or text.
     *
     * @return array<string, mixed>
     */
    private function placeholder(CommentRecord $comment): array
    {
        return array_replace(self::comment($comment, null), [
            'text' => ($this->placeholder)(),
            'hasAudio' => false,
        ]);
    }

    /**
     * One comment. Without a profile row, `profile` is `{}` and `author` is left out, as the original did.
     *
     * @return array<string, mixed>
     */
    public static function comment(CommentRecord $comment, ?ProfileRecord $profile): array
    {
        $edited = $comment->createdAt < $comment->updatedAt;
        $formatted = ['_id' => $comment->id, 'profile' => null === $profile ? new stdClass() : self::profile($profile)];
        if (null !== $profile) {
            $formatted['author'] = $profile->author;
        }

        return $formatted + [
            'text' => $comment->text,
            'language' => $comment->language,
            'timestamp' => ApiDate::fromSql($edited ? $comment->updatedAt : $comment->createdAt),
            'likes' => $comment->likesCount,
            'authorLiked' => false,
            'repliesCount' => $comment->repliesCount,
            'isEdited' => $edited,
            'root' => $comment->root,
            'visible' => $comment->visible,
            'hasAudio' => $comment->hasAudio,
            'rankingScore' => $comment->rankingScore,
        ];
    }

    /**
     * Profile variant L. Optional fields the profile does not have are left out, as Mongo's projection did.
     * `online` and `lastSeen` are the recorded values without presence tracking (out of scope): never online.
     *
     * @return array<string, mixed>
     */
    public static function profile(ProfileRecord $profile): array
    {
        $formatted = ['_id' => $profile->id, 'author' => $profile->author, 'name' => $profile->name];
        $optional = [
            'given_name' => $profile->givenName,
            'family_name' => $profile->familyName,
            'picture' => $profile->picture,
            'locale' => $profile->locale,
        ];

        return $formatted + array_filter($optional, static fn (?string $value): bool => null !== $value) + [
            'created_at' => ApiDate::fromSql($profile->createdAt),
            'followersCount' => $profile->followersCount,
            'followingCount' => $profile->followingCount,
            'commentsCount' => $profile->commentsCount,
            'visibility' => self::VISIBILITY[$profile->settings->privacyShowActivity] ?? 'private',
            // Variant L is built with no session user, so never following, as in the original: the thread is cached
            // for every reader, so the reader's follows (decision D89) are not applied here.
            'isFollowing' => false,
            'avatarFrameUrl' => null,
            'avatarFrameType' => null,
            'levelName' => null,
            'online' => false,
            'lastSeen' => null,
        ];
    }
}
