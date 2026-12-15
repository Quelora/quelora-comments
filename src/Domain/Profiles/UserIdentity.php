<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles;

use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Id\AuthorId;
use Quelora\Comments\Infrastructure\Text\JsString;

/**
 * What a profile takes from a WordPress account: the claims the original SSO token carried (`author`, `email`,
 * `given_name`, `family_name`, `picture`, `locale`), read from the user instead of a token in local mode
 * (specs/widget-integration.md §7.3). Values are normalized as the Profile schema's setters do.
 *
 * @immutable
 */
final class UserIdentity
{
    /**
     * Size of the `given_name` and `family_name` columns, in characters. WordPress does not bound user meta, and a
     * value the column cannot hold would make every write of the profile fail.
     */
    private const NAME_LENGTH = 255;

    public string $author;

    public ?string $email;

    public string $givenName;

    public string $familyName;

    /**
     * @param int         $userId     WordPress user id.
     * @param string|null $email      `user_email`; trimmed and lowercased here (the schema's setters).
     * @param string      $givenName  `first_name`.
     * @param string      $familyName `last_name`.
     * @param string|null $picture    `get_avatar_url()`; null when WordPress gives none or the site shows no avatars.
     * @param string|null $locale     The locale the original SSO token sent (`get_locale()`).
     * @throws InvalidArgumentException When the user id is not positive.
     */
    public function __construct(
        public int $userId,
        ?string $email,
        string $givenName,
        string $familyName,
        public ?string $picture,
        public ?string $locale
    ) {
        $this->author = AuthorId::fromUserId($userId);
        // WordPress only stores ASCII addresses (is_email()), so ASCII lowercasing equals the schema's setter.
        $email = null === $email ? '' : strtolower(JsString::trim($email));
        $this->email = '' === $email ? null : $email;
        // mb_substr() is always available: WordPress ships a fallback (wp-includes/compat.php).
        $this->givenName = mb_substr($givenName, 0, self::NAME_LENGTH, 'UTF-8');
        $this->familyName = mb_substr($familyName, 0, self::NAME_LENGTH, 'UTF-8');
    }

    /**
     * The name `generateUniqueName` falls back to: given and family name joined without a space, then trimmed, as
     * `ensureProfileExists` builds it.
     */
    public function fullName(): string
    {
        return JsString::trim($this->givenName . $this->familyName);
    }
}
