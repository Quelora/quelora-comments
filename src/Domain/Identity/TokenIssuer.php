<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

use Closure;
use JsonException;
use Quelora\Comments\Domain\Profiles\UserIdentity;
use Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable;
use Quelora\Comments\Infrastructure\Crypto\InvalidEncryptionKey;

/**
 * Signs user tokens (specs/widget-integration.md §7.3, decision D3), with the key of the site's mode (TokenKey): the
 * site's own secret in local mode, the cloud widget secret in cloud mode (specs/cloud-mode.md §5.2, decision D97).
 *
 * The claims are those of the original plugin's `generate_sso_token()` without `email` (D3: the token sits in
 * `localStorage`, exposed to any script injection on the site), plus `uid`, which spares the API a lookup from
 * `author` back to the user. The same claims in both modes: the cloud reads `author` and checks only the signature and
 * `exp`, and learns the e-mail address through the profile sync (D97). There is no `sid`: D3 rules out a per-request
 * revocation lookup and relies on the short lifetime instead.
 */
final class TokenIssuer
{
    /**
     * Token lifetime in seconds (D3); the front end renews five minutes before expiry.
     */
    public const TTL_SECONDS = 900;

    /** @var Closure(): int */
    private Closure $clock;

    /**
     * @param TokenKey       $key   The signing secret and the API the token is for (`iss` and `aud`).
     * @param Closure(): int $clock Current Unix time in seconds.
     */
    public function __construct(private TokenKey $key, Closure $clock)
    {
        $this->clock = $clock;
    }

    /**
     * Signs a token for the user.
     *
     * @throws CryptoUnavailable    When the secret cannot be stored or read (no OpenSSL).
     * @throws InvalidEncryptionKey When the configured encryption key is malformed.
     * @throws JsonException        When a profile hint cannot be encoded (invalid UTF-8 in user meta).
     * @throws TokenKeyUnavailable  When the mode's secret is missing (cloud mode without a widget secret).
     */
    public function issue(UserIdentity $user): IssuedToken
    {
        $issuedAt = ($this->clock)();
        $expiresAt = $issuedAt + self::TTL_SECONDS;
        $issuer = $this->key->issuer();
        $claims = [
            'iss' => $issuer,
            'sub' => $user->author,
            'aud' => $issuer,
            'iat' => $issuedAt,
            'exp' => $expiresAt,
            'given_name' => $user->givenName,
            'family_name' => $user->familyName,
            'picture' => $user->picture ?? '',
            'locale' => $user->locale ?? '',
            'author' => $user->author,
            'uid' => $user->userId,
        ];

        return new IssuedToken(
            HmacJwt::encode($claims, $this->key->secret()),
            $expiresAt * 1000,
            $user->author,
            self::TTL_SECONDS
        );
    }
}
