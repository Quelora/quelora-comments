<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles;

use Closure;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Settings\JsValue;
use Quelora\Comments\Infrastructure\Text\JsString;

/**
 * A member's edit of their public fields, resolved from the body of `PATCH /profile/update-fields` as
 * `updateProfileFields` resolved it (specs/public-api.md §6): the first failed check refuses the whole edit, with the
 * original's verbatim message (the widget matches on it), and nothing is stored.
 *
 * Differences from the original, each deliberate:
 * - Passwords belong to WordPress (decision D1; specs/data-model.md §4.1): the widget cannot change one. A request
 *   with a new password is refused with the original's messages, in this order: no current password, a new one too
 *   weak, then "Current password incorrect." whatever was typed. The current password is never checked, so this
 *   route is no way to guess it.
 * - `vaultPepper` (enterprise chat) is validated as the original did, then ignored.
 * - Names are sanitized as WordPress sanitizes text fields, and cut to the column's 255 characters.
 *
 * @immutable
 */
final class ProfileEdit
{
    private const NAME_PATTERN = '/^[a-zA-Z0-9]{3,15}$/D';

    private const VAULT_PEPPER = '/^[a-f0-9]{64}$/iD';

    /**
     * Size of the `given_name` and `family_name` columns, in characters.
     */
    private const NAME_LENGTH = 255;

    /**
     * Shortest accepted password, in UTF-16 units (`password.length`).
     */
    private const PASSWORD_LENGTH = 8;

    /**
     * @param string|null $refusal    The original's message when the edit is refused; null when it is accepted.
     * @param int         $status     HTTP status of a refusal (business errors answer 200, as in the original).
     * @param string      $name       Handle after the edit.
     * @param string|null $givenName  Given name after the edit.
     * @param string|null $familyName Family name after the edit.
     * @param bool        $changed    Whether anything differs from the stored profile.
     */
    private function __construct(
        public ?string $refusal,
        public int $status,
        public string $name,
        public ?string $givenName,
        public ?string $familyName,
        public bool $changed
    ) {
    }

    /**
     * Resolves the request body against the stored profile.
     *
     * @param array<string, mixed>   $body      The JSON body's fields.
     * @param Closure(string): bool   $nameTaken Whether another profile has exactly this handle.
     * @param Closure(string): string $sanitize  Cleans a submitted name (`sanitize_text_field`).
     */
    public static function resolve(ProfileRecord $profile, array $body, Closure $nameTaken, Closure $sanitize): self
    {
        $name = $profile->name;
        if (JsValue::truthy($body['name'] ?? null)) {
            $requested = JsString::of($body['name']);
            if ($requested !== $profile->name) {
                if (1 !== preg_match(self::NAME_PATTERN, $requested)) {
                    return self::refuse($profile, 'Invalid username format.');
                }
                if ($nameTaken($requested)) {
                    return self::refuse($profile, 'Username is already taken.');
                }
                $name = $requested;
            }
        }

        $givenName = self::name($body, 'given_name', $profile->givenName, $sanitize);
        $familyName = self::name($body, 'family_name', $profile->familyName, $sanitize);

        $password = self::password($body);
        if (null !== $password) {
            return self::refuse($profile, $password);
        }
        if (
            JsValue::truthy($body['vaultPepper'] ?? null)
            && 1 !== preg_match(self::VAULT_PEPPER, JsString::of($body['vaultPepper']))
        ) {
            return self::refuse($profile, 'Invalid vaultPepper format. Expected SHA-256 hex string.', 400);
        }

        return new self(
            null,
            200,
            $name,
            $givenName,
            $familyName,
            $name !== $profile->name || $givenName !== $profile->givenName || $familyName !== $profile->familyName
        );
    }

    /**
     * A name field after the edit: unchanged when absent from the body, removed by `null`.
     *
     * @param array<string, mixed>   $body
     * @param Closure(string): string $sanitize
     */
    private static function name(array $body, string $field, ?string $current, Closure $sanitize): ?string
    {
        if (!array_key_exists($field, $body)) {
            return $current;
        }
        if (null === $body[$field]) {
            return null;
        }

        return mb_substr($sanitize(JsString::of($body[$field])), 0, self::NAME_LENGTH, 'UTF-8');
    }

    /**
     * The refusal of a password change, or null when the body asks for none.
     *
     * @param array<string, mixed> $body
     */
    private static function password(array $body): ?string
    {
        if (!JsValue::truthy($body['password'] ?? null)) {
            return null;
        }
        if (!JsValue::truthy($body['password_original'] ?? null)) {
            return 'Current password required.';
        }
        if (!self::strong(JsString::of($body['password']))) {
            return 'Password too weak.';
        }

        return 'Current password incorrect.';
    }

    /**
     * The original's strength rule: at least 8 characters, a lowercase and an uppercase letter, and a character that
     * is neither a letter, a digit nor a space (digits are not required).
     */
    private static function strong(string $password): bool
    {
        return JsString::length($password) >= self::PASSWORD_LENGTH
            && 1 === preg_match('/[a-z]/', $password)
            && 1 === preg_match('/[A-Z]/', $password)
            && 1 === preg_match('/[^a-zA-Z0-9\s]/u', $password);
    }

    /**
     * A refused edit: the stored values, unchanged.
     */
    private static function refuse(ProfileRecord $profile, string $message, int $status = 200): self
    {
        return new self($message, $status, $profile->name, $profile->givenName, $profile->familyName, false);
    }
}
