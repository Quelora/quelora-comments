<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;

/**
 * Finds the members the profile routes address: by `author` in the path (`{author}`, `{userId}`, `{targetId}` are
 * all author hashes, specs/public-api.md §6) or by handle (`@name` mentions).
 *
 * A malformed value is unknown without a query: authors are 64 lowercase hexadecimal characters
 * (specs/identifiers.md) and handles 3 to 15 letters or digits, and the columns compare bytes. A deleted member is
 * unknown too: their personal data was erased with their account, and their profile is not shown again.
 */
final class ProfileDirectory
{
    private const AUTHOR = '/^[0-9a-f]{64}$/D';

    private const NAME = '/^[a-zA-Z0-9]{3,15}$/D';

    /**
     * @param ProfileRepository $profiles Profile storage.
     */
    public function __construct(private ProfileRepository $profiles)
    {
    }

    /**
     * The member with this author hash, or null.
     *
     * @throws DatabaseError
     */
    public function byAuthor(string $author): ?ProfileRecord
    {
        if (1 !== preg_match(self::AUTHOR, $author)) {
            return null;
        }

        return self::active($this->profiles->findByAuthor($author));
    }

    /**
     * The member with exactly this handle (case-sensitive, as the original's `findOne({name})`), or null.
     *
     * @throws DatabaseError
     */
    public function byName(string $name): ?ProfileRecord
    {
        if (1 !== preg_match(self::NAME, $name)) {
            return null;
        }

        return self::active($this->profiles->findByName($name));
    }

    /**
     * The profile unless it is deleted.
     */
    private static function active(?ProfileRecord $profile): ?ProfileRecord
    {
        return null === $profile || $profile->isDeleted ? null : $profile;
    }
}
