<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Profiles;

use Quelora\Comments\Domain\Follows\FollowRelations;
use Quelora\Comments\Domain\Profiles\ProfilePrivacy;
use Quelora\Comments\Extensions\ProfileDecorations;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Blocks\BlockRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Http\ApiDate;

/**
 * The profile object of the profile routes (specs/public-api.md §6): P-FULL for the owner, P-PUBLIC for anybody else.
 * Every key the widget reads is present; the e-mail address never is.
 *
 * Follows (decision D89): `followers` and `following` hold the first 25 of each, newest first with their `rel_id`, as
 * the first page of the `follower` and `followed` searches the widget continues with, `followRequests` (the owner's
 * view) the pending requests, `counts.followers` and `counts.following` the stored counters, and every flag (the
 * header's `isFollowing` and `isFollowRequestSent`, the list items', the activity items' authors) is the viewer's,
 * read in one statement. While the administrator has following switched off, the lists are empty, the counts 0 and
 * the flags false, as before followers existed. Follow suggestions are out of scope: `suggestions` is always empty.
 * Presence and gamification are out of scope: their keys carry the community edition's constants, unless an enabled
 * extension decorates the profile (ProfileDecorations, specs/gamification.md §8.4).
 *
 * Privacy (decision D31): `blocked` lists the owner's blocks for the owner only, and when the owner's `showActivity`
 * hides their activity from the viewer, `activity` is left out and `bookmarks` is empty.
 */
final class ProfilePresenter
{
    /**
     * @param ProfileLists    $lists     The activity lists, bookmarks and follow lists.
     * @param ActivityItems   $items     The blocked items.
     * @param BlockRepository $blocks    The owner's blocks.
     * @param FollowRelations $relations The viewer's flags, and whether following is on.
     * @param ProfileDecorations|null $decorations The enabled extensions' fields of the profile, after the cached
     *                                             lists; null for none.
     */
    public function __construct(
        private ProfileLists $lists,
        private ActivityItems $items,
        private BlockRepository $blocks,
        private FollowRelations $relations,
        private ?ProfileDecorations $decorations = null
    ) {
    }

    /**
     * The profile as `$viewer` sees it.
     *
     * @param ProfileRecord|null $viewer      The signed-in member's profile; null when they have none yet.
     * @param bool               $suggestions Whether the owner's view carries `suggestions` (not on update-media and
     *                                        the own mention).
     * @param bool               $presence    Whether `online` (and, for the owner, `lastSeen`) is added (the two
     *                                        `get` routes).
     * @return array<string, mixed>
     * @throws DatabaseError
     */
    public function present(ProfileRecord $profile, ?ProfileRecord $viewer, bool $suggestions, bool $presence): array
    {
        $own = ProfilePrivacy::isOwner($profile, $viewer);
        $following = $this->relations->enabled();
        $follows = $following
            ? $this->lists->follows($profile)
            : ['followers' => [], 'following' => [], 'requests' => []];
        $shown = self::header($profile);
        if (!$own) {
            // D163: a member's moderation reputation is not shown to other members.
            unset($shown['trust']);
        }
        if ($own) {
            $shown += [
                'gamification' => null,
                'settings' => self::settings($profile),
                'followRequests' => $follows['requests'],
            ];
        }
        $blocked = ProfilePrivacy::showsBlocked($profile, $viewer)
            ? $this->items->blocked($this->blocks->listByBlocker($profile->id))
            : [];
        $shown += ['followers' => $follows['followers'], 'following' => $follows['following'], 'blocked' => $blocked];
        if ($this->relations->seesActivity($profile, $viewer)) {
            $lists = $this->lists->firstItems($profile);
            $viewerAuthor = $viewer?->author;
            $shown['activity'] = [
                'likes' => ActivityItems::withOwnership($lists['likes'], $viewerAuthor),
                'comments' => ActivityItems::withOwnership($lists['comments'], $viewerAuthor),
                'shares' => $lists['shares'],
            ];
            $shown['bookmarks'] = $lists['bookmarks'];
        } else {
            $shown['bookmarks'] = [];
        }
        if ($own && $suggestions) {
            $shown['suggestions'] = [];
        }
        $shown['counts'] = [
            'followers' => $following ? $profile->followersCount : 0,
            'following' => $following ? $profile->followingCount : 0,
            'likes' => $profile->likesCount,
            'comments' => $profile->commentsCount,
            'shares' => $profile->sharesCount,
            'bookmarks' => $profile->bookmarksCount,
        ];
        if ($presence) {
            // D163: when a member was last seen is theirs; another member gets only `online`.
            $shown += $own ? ['online' => false, 'lastSeen' => null] : ['online' => false];
        }
        $shown = $this->withFlags($shown, $profile, $viewer);

        return null === $this->decorations ? $shown : $this->decorations->profile($shown);
    }

    /**
     * The viewer's flags everywhere the profile carries them, from one read of the viewer's relations: the header
     * (the owner), the follow lists and the authors of the activity items.
     *
     * @param array<string, mixed> $shown
     * @return array<string, mixed>
     * @throws DatabaseError
     */
    private function withFlags(array $shown, ProfileRecord $profile, ?ProfileRecord $viewer): array
    {
        $listed = [
            'followers' => $shown['followers'],
            'following' => $shown['following'],
            'likes' => $shown['activity']['likes'] ?? [],
            'comments' => $shown['activity']['comments'] ?? [],
        ];
        $ids = [$profile->id];
        foreach ($listed as $items) {
            array_push($ids, ...FollowRelations::idsIn($items));
        }
        $flags = $this->relations->flagsFor($viewer, $ids);
        if ([] === $flags) {
            return $shown;
        }
        $shown['isFollowing'] = $flags[$profile->id]['isFollowing'] ?? false;
        $shown['isFollowRequestSent'] = $flags[$profile->id]['isFollowRequestSent'] ?? false;
        $shown['followers'] = FollowRelations::apply($listed['followers'], $flags);
        $shown['following'] = FollowRelations::apply($listed['following'], $flags);
        if (isset($shown['activity'])) {
            $shown['activity']['likes'] = FollowRelations::apply($listed['likes'], $flags);
            $shown['activity']['comments'] = FollowRelations::apply($listed['comments'], $flags);
        }

        return $shown;
    }

    /**
     * The fields every view starts with.
     *
     * @return array<string, mixed>
     */
    private static function header(ProfileRecord $profile): array
    {
        $optional = [
            'given_name' => $profile->givenName,
            'family_name' => $profile->familyName,
            'picture' => $profile->picture,
            'background' => $profile->background,
            'locale' => $profile->locale,
        ];

        return ['_id' => $profile->id, 'author' => $profile->author, 'name' => $profile->name]
            + array_filter($optional, static fn (?string $value): bool => null !== $value)
            + [
                'trust' => [
                    'score' => $profile->trustScore,
                    'level' => $profile->trustLevel,
                    'last_calc' => ApiDate::fromSql($profile->trustLastCalc),
                ],
                'created_at' => ApiDate::fromSql($profile->createdAt),
                'updated_at' => ApiDate::fromSql($profile->updatedAt),
                'visibility' => 'onlyme' === $profile->settings->privacyShowActivity ? 'private' : 'public',
                'followerApproval' => $profile->settings->privacyFollowerApproval,
                'isFollowing' => false,
                'isFollowRequestSent' => false,
                'avatarFrameUrl' => null,
                'avatarFrameType' => null,
                'levelName' => null,
                'levelOrder' => null,
            ];
    }

    /**
     * The owner's `settings` object. The original's Mongo subdocument `_id` keys are not sent (specs/public-api.md
     * §6, "settings structure").
     *
     * @return array<string, array<string, bool|string>>
     */
    private static function settings(ProfileRecord $profile): array
    {
        $settings = $profile->settings;

        return [
            'notifications' => [
                'web' => $settings->notificationsWeb,
                'email' => $settings->notificationsEmail,
                'push' => $settings->notificationsPush,
                'newFollowers' => $settings->notificationsNewFollowers,
                'postLikes' => $settings->notificationsPostLikes,
                'comments' => $settings->notificationsComments,
                'newPost' => $settings->notificationsNewPost,
            ],
            'privacy' => [
                'followerApproval' => $settings->privacyFollowerApproval,
                'showActivity' => $settings->privacyShowActivity,
            ],
            'interface' => [
                'defaultLanguage' => $settings->interfaceDefaultLanguage,
                'defaultTheme' => $settings->interfaceDefaultTheme,
            ],
            'session' => ['rememberSession' => $settings->sessionRememberSession],
        ];
    }
}
