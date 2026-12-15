<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Follows;

use Quelora\Comments\Domain\Profiles\ProfilePrivacy;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;

/**
 * The viewer's relation flags (`hydrateUserRelations`, specs/public-api.md §6, "List item shapes"):
 * `isFollowing` (the viewer follows the profile), `isFollower` (the profile follows the viewer) and
 * `isFollowRequestSent` (the viewer's request to the profile is pending). All false for the viewer's own profile,
 * for a viewer without a profile, and while following is switched off (decision D89).
 *
 * Lists are cached for every viewer with false flags; withFlags() sets them for the viewer afterwards, reading the
 * relations of the whole list in one statement.
 */
final class FollowRelations
{
    /**
     * Flags of a profile the viewer has no relation with.
     */
    public const NONE = ['isFollowing' => false, 'isFollower' => false, 'isFollowRequestSent' => false];

    /**
     * @param FollowRepository $follows  Who follows whom.
     * @param FollowingSwitch  $switch   The administrator's switch.
     */
    public function __construct(private FollowRepository $follows, private FollowingSwitch $switch)
    {
    }

    /**
     * Whether members can follow each other.
     */
    public function enabled(): bool
    {
        return $this->switch->enabled();
    }

    /**
     * Whether the viewer follows the profile (false while following is off).
     *
     * @throws DatabaseError
     */
    public function follows(?ProfileRecord $viewer, ProfileRecord $profile): bool
    {
        return null !== $viewer && $viewer->id !== $profile->id && $this->enabled()
            && null !== $this->follows->find($viewer->id, $profile->id);
    }

    /**
     * Whether the viewer may see the profile's comments, likes, shares and bookmarks (ProfilePrivacy), reading the
     * follow only when the owner shows their activity to followers.
     *
     * @throws DatabaseError
     */
    public function seesActivity(ProfileRecord $profile, ?ProfileRecord $viewer): bool
    {
        $needsFollow = ProfilePrivacy::FOLLOWERS === $profile->settings->privacyShowActivity
            && !ProfilePrivacy::isOwner($profile, $viewer);

        return ProfilePrivacy::showsActivity($profile, $viewer, $needsFollow && $this->follows($viewer, $profile));
    }

    /**
     * The viewer's flags for each profile id; ids without a relation are left out (they are NONE).
     *
     * @param list<string> $profileIds
     * @return array<string, array{isFollowing: bool, isFollower: bool, isFollowRequestSent: bool}>
     * @throws DatabaseError
     */
    public function flagsFor(?ProfileRecord $viewer, array $profileIds): array
    {
        $ids = array_values(array_filter(
            array_unique($profileIds),
            static fn (string $id): bool => null !== $viewer && $id !== $viewer->id
        ));
        if (null === $viewer || [] === $ids || !$this->enabled()) {
            return [];
        }
        $flags = [];
        foreach ($this->follows->relations($viewer->id, $ids) as $id => $relation) {
            $flags[$id] = [
                'isFollowing' => $relation['following'],
                'isFollower' => $relation['follower'],
                'isFollowRequestSent' => $relation['requested'],
            ];
        }

        return $flags;
    }

    /**
     * Sets the viewer's flags on items that carry them (see apply()), reading the relations of every item in one
     * statement.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    public function withFlags(array $items, ?ProfileRecord $viewer): array
    {
        return self::apply($items, $this->flagsFor($viewer, self::idsIn($items)));
    }

    /**
     * Adds the viewer's flags after the fields of items that name their profile under `$idKey` (the like lists'
     * `profileId`), reading the relations of every item in one statement.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    public function appendFlags(array $items, ?ProfileRecord $viewer, string $idKey): array
    {
        $ids = [];
        foreach ($items as $item) {
            if (is_string($item[$idKey] ?? null)) {
                $ids[] = $item[$idKey];
            }
        }
        $flags = $this->flagsFor($viewer, $ids);

        return array_map(
            static fn (array $item): array => $item + ($flags[$item[$idKey] ?? ''] ?? self::NONE),
            $items
        );
    }

    /**
     * Sets flags on items that carry them: on the item itself (keyed by its `_id`), and on its `author` stub (keyed
     * by the stub's `_id`); a profile without flags in `$flags` gets NONE. Other items are left as they are.
     *
     * @param list<array<string, mixed>>                                                      $items
     * @param array<string, array{isFollowing: bool, isFollower: bool, isFollowRequestSent: bool}> $flags
     * @return list<array<string, mixed>>
     */
    public static function apply(array $items, array $flags): array
    {
        foreach ($items as $index => $item) {
            if (self::holdsFlags($item)) {
                $items[$index] = array_replace($item, $flags[$item['_id']] ?? self::NONE);
            }
            $author = $item['author'] ?? null;
            if (is_array($author) && self::holdsFlags($author)) {
                $items[$index]['author'] = array_replace($author, $flags[$author['_id']] ?? self::NONE);
            }
        }

        return $items;
    }

    /**
     * The profile ids the items hold flags for.
     *
     * @param list<array<string, mixed>> $items
     * @return list<string>
     */
    public static function idsIn(array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            if (self::holdsFlags($item)) {
                $ids[] = $item['_id'];
            }
            $author = $item['author'] ?? null;
            if (is_array($author) && self::holdsFlags($author)) {
                $ids[] = $author['_id'];
            }
        }

        return $ids;
    }

    /**
     * Whether a shape carries the flags of the profile its `_id` names.
     *
     * @param array<mixed> $shape
     * @phpstan-assert-if-true array{_id: string} $shape
     */
    private static function holdsFlags(array $shape): bool
    {
        return array_key_exists('isFollowing', $shape) && is_string($shape['_id'] ?? null);
    }
}
