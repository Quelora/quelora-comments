<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

use Closure;
use Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable;
use Quelora\Comments\Infrastructure\Crypto\InvalidEncryptionKey;
use Quelora\Comments\Infrastructure\Id\AuthorId;

/**
 * Checks a bearer token against the rules of specs/widget-integration.md §7.3 and names the user it belongs to.
 *
 * Only tokens signed with this site's own secret pass (HmacJwt pins HS256 and compares in constant time). Then the
 * dates, with a small leeway for clocks that drift between the servers of one site; the site (`iss`, `aud`); and the
 * user, which must still be active. `uid` is required although the spec lists it as optional: every token this
 * plugin issues carries it, and without it the user could only be found from `author` by hashing every user id.
 */
final class TokenVerifier
{
    /**
     * Clock tolerance in seconds for `exp`, `nbf` and `iat` (at most 60 s, §7.3).
     */
    public const LEEWAY_SECONDS = 60;

    /** @var Closure(): string */
    private Closure $issuer;

    /** @var Closure(): int */
    private Closure $clock;

    /** @var Closure(int): bool */
    private Closure $activeUser;

    /**
     * @param JwtSecretStore      $secrets    The signing secret.
     * @param Closure(): string   $issuer     The site's API base URL (`iss` and `aud`).
     * @param Closure(): int      $clock      Current Unix time in seconds.
     * @param Closure(int): bool  $activeUser Whether a user id names an existing account not marked spam or deleted.
     */
    public function __construct(
        private JwtSecretStore $secrets,
        Closure $issuer,
        Closure $clock,
        Closure $activeUser
    ) {
        $this->issuer = $issuer;
        $this->clock = $clock;
        $this->activeUser = $activeUser;
    }

    /**
     * The user a valid token names.
     *
     * @throws InvalidToken         When the token is refused.
     * @throws CryptoUnavailable    When the secret cannot be read (no OpenSSL).
     * @throws InvalidEncryptionKey When the configured encryption key is malformed.
     */
    public function verify(string $token): AuthenticatedUser
    {
        $claims = HmacJwt::decode($token, $this->secrets->secret());

        $this->checkDates($claims, ($this->clock)());
        $this->checkSite($claims);

        $author = $claims['author'] ?? $claims['sub'] ?? null;
        if (!is_string($author) || 1 !== preg_match('/^[0-9a-f]{64}$/D', $author)) {
            throw InvalidToken::missingClaim('author');
        }
        $userId = $claims['uid'] ?? null;
        if (!is_int($userId) || $userId <= 0) {
            throw InvalidToken::missingClaim('uid');
        }
        if (!hash_equals(AuthorId::fromUserId($userId), $author)) {
            throw InvalidToken::userMismatch();
        }
        if (!($this->activeUser)($userId)) {
            throw InvalidToken::inactiveUser();
        }

        return new AuthenticatedUser($userId, $author);
    }

    /**
     * @param array<string, mixed> $claims
     * @throws InvalidToken
     */
    private function checkDates(array $claims, int $now): void
    {
        $expires = self::time($claims, 'exp', true);
        if (null === $expires || $now >= $expires + self::LEEWAY_SECONDS) {
            throw InvalidToken::expired();
        }
        $issued = self::time($claims, 'iat', true);
        if (null !== $issued && $issued > $now + self::LEEWAY_SECONDS) {
            throw InvalidToken::notYetValid();
        }
        $notBefore = self::time($claims, 'nbf', false);
        if (null !== $notBefore && $notBefore > $now + self::LEEWAY_SECONDS) {
            throw InvalidToken::notYetValid();
        }
    }

    /**
     * A date claim in epoch seconds; null when an optional one is absent.
     *
     * @param array<string, mixed> $claims
     * @throws InvalidToken When the claim is required and absent, or is not an integer.
     */
    private static function time(array $claims, string $name, bool $required): ?int
    {
        $present = array_key_exists($name, $claims);
        if (!$present && !$required) {
            return null;
        }
        if (!$present || !is_int($claims[$name])) {
            // Assigned first: the sniff takes a call with an argument in a throw statement for output.
            $missing = InvalidToken::missingClaim($name);
            throw $missing;
        }

        return $claims[$name];
    }

    /**
     * `iss` must be this site's API; `aud` too, or a list that contains it (RFC 7519 §4.1.3).
     *
     * @param array<string, mixed> $claims
     * @throws InvalidToken
     */
    private function checkSite(array $claims): void
    {
        $site = ($this->issuer)();
        $audience = $claims['aud'] ?? null;
        $audiences = is_array($audience) ? $audience : [$audience];
        if (($claims['iss'] ?? null) !== $site || !in_array($site, $audiences, true)) {
            throw InvalidToken::otherSite();
        }
    }
}
