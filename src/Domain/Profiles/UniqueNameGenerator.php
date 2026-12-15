<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles;

use Closure;
use Quelora\Comments\Infrastructure\Database\Clock;

/**
 * The original `generateUniqueName(email, name)` (quelora-common/models/Profile.js; specs/data-model.md §4.3).
 *
 * The handle is the e-mail's local part, or else the full name, lowercased and reduced to `a-z0-9`; `user` when
 * nothing is left; padded with random digits to 3 characters and cut to 15. When that is taken, up to ten random
 * 4-digit suffixes are tried on the first 11 characters; then `user` plus the last 8 digits of the epoch
 * milliseconds is returned unchecked, as in the original. The caller's insert catches a collision through the unique
 * index on `name` and asks again.
 */
final class UniqueNameGenerator
{
    /**
     * Attempts with a random suffix before the time-based fallback.
     */
    private const MAX_ATTEMPTS = 10;

    /** @var Closure(string): bool */
    private Closure $nameExists;

    /** @var Closure(int, int): int */
    private Closure $randomInt;

    /**
     * @param Closure(string): bool  $nameExists Whether any profile uses the name (table-wide, case-sensitive).
     * @param Closure(int, int): int $randomInt  Uniform integer in [min, max], like random_int().
     * @param Clock                  $clock      Source of the fallback's milliseconds.
     */
    public function __construct(Closure $nameExists, Closure $randomInt, private Clock $clock)
    {
        $this->nameExists = $nameExists;
        $this->randomInt = $randomInt;
    }

    /**
     * A name that no profile used when it was checked.
     *
     * @param string|null $email The e-mail address; its local part is preferred.
     * @param string|null $name  The full name, used when the e-mail yields nothing.
     */
    public function generate(?string $email, ?string $name): string
    {
        $base = '';
        // JavaScript truthiness: null and '' are skipped alike.
        if (null !== $email && '' !== $email) {
            $base = self::sanitize(explode('@', $email, 2)[0]);
        }
        if ('' === $base && null !== $name && '' !== $name) {
            $base = self::sanitize($name);
        }
        if ('' === $base) {
            $base = 'user';
        }
        while (strlen($base) < 3) {
            $base .= (string) ($this->randomInt)(0, 9);
        }

        $candidate = substr($base, 0, 15);
        if (!($this->nameExists)($candidate)) {
            return $candidate;
        }

        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++) {
            // Math.floor(Math.random() * 9000) + 1000: always four digits.
            $suffix = (string) ($this->randomInt)(1000, 9999);
            $suffixed = substr($base, 0, 15 - strlen($suffix)) . $suffix;
            if (!($this->nameExists)($suffixed)) {
                return $suffixed;
            }
        }

        return substr('user' . substr((string) $this->clock->milliseconds(), -8), 0, 15);
    }

    /**
     * JavaScript `str.toLowerCase().replace(/[^a-z0-9]/g, '')`: Unicode lowercasing first, then an ASCII filter, so
     * accented letters are dropped rather than transliterated.
     *
     * WordPress does not require mbstring. Without it the ASCII strtolower() is used; it differs only for the few
     * characters whose lowercase form contains an ASCII letter (U+0130, U+212A), which are then dropped.
     */
    private static function sanitize(string $value): string
    {
        $lower = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);

        return (string) preg_replace('/[^a-z0-9]/', '', $lower);
    }
}
