<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Sync;

use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Domain\Profiles\WordPressUsers;
use Quelora\Comments\Infrastructure\Text\JsString;

/**
 * Sends WordPress users to the cloud's profiles batch-upsert (specs/cloud-mode.md §7.1) and records each as synced to
 * the `cid` (CloudProfileSync), for the profile upsert job and the backfill.
 *
 * Each item carries every field the plugin owns of a profile, so a value removed in WordPress is removed in the cloud
 * too (C6): `author`, `given_name`, `family_name`, `email`, `picture` and `locale`. The cloud applies the names, the
 * e-mail address and the locale of an existing profile when they are strings, an empty string clearing one, and keeps
 * them when they are null or absent; it sets `picture` to what the item carries, null clearing it (a picture the
 * member uploaded in the cloud stays). So a cleared name or e-mail address is sent as an empty string and a missing
 * picture as null. `locale` is the account's locale, else the site's (WordPressUsers::locale()), and is left out only
 * when WordPress names none. The cloud generates the public `name` itself. Users that no longer exist are left out.
 *
 * The cloud ignores a name longer than 100 characters and keeps the one it has, while WordPress takes 255: each name
 * is sent cut to the cloud's length.
 */
final class CloudProfiles
{
    /**
     * The longest `given_name` or `family_name` the cloud takes, in JavaScript characters (UTF-16 code units).
     */
    private const NAME_LENGTH = 100;

    /**
     * @param WordPressUsers   $users The users' profile data.
     * @param CloudProfileSync $sync  Records the users synced.
     */
    public function __construct(private WordPressUsers $users, private CloudProfileSync $sync)
    {
    }

    /**
     * Sends the users in one call; does nothing when none exists.
     *
     * @param list<mixed> $userIds
     * @throws CloudFailure
     */
    public function send(CloudSyncApi $api, array $userIds): void
    {
        $items = $this->items($userIds);
        if ([] === $items) {
            return;
        }
        $api->upsertProfiles(array_values($items));
        $cid = $api->cid();
        foreach (array_keys($items) as $userId) {
            $this->sync->synced($userId, $cid);
        }
    }

    /**
     * The items of the users that exist, by user id.
     *
     * @param list<mixed> $userIds
     * @return array<int, array<string, string|null>>
     */
    public function items(array $userIds): array
    {
        $items = [];
        foreach ($userIds as $id) {
            $identity = is_int($id) ? $this->users->identity($id) : null;
            if (null === $identity) {
                continue;
            }
            $item = [
                'author' => $identity->author,
                'given_name' => self::name($identity->givenName),
                'family_name' => self::name($identity->familyName),
                'email' => $identity->email ?? '',
                'picture' => $identity->picture,
            ];
            $locale = $this->users->locale($identity->userId);
            if (null !== $locale) {
                $item['locale'] = $locale;
            }
            $items[$identity->userId] = $item;
        }

        return $items;
    }

    /**
     * A name cut to the cloud's length, without splitting a character. The cloud measures in UTF-16 code units, so a
     * character outside the Basic Multilingual Plane (an emoji) counts twice and the cut may keep fewer characters.
     */
    private static function name(string $name): string
    {
        // mb_substr() is always available: WordPress ships a fallback (wp-includes/compat.php).
        $name = mb_substr($name, 0, self::NAME_LENGTH, 'UTF-8');
        while (JsString::length($name) > self::NAME_LENGTH) {
            $name = mb_substr($name, 0, -1, 'UTF-8');
        }

        return $name;
    }
}
