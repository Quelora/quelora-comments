<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Notifications\Email;

use Closure;
use Quelora\Comments\Domain\Identity\Base64Url;

/**
 * The unsubscribe link of a notification e-mail: the recipient's profile id and an HMAC-SHA256 of it, so the link
 * turns off that member's e-mails without a login and cannot be made for another member.
 *
 * The key is derived from a site secret (the WordPress `auth` salt in production) with a context of its own, so the
 * signature is of no use anywhere else. Links do not expire: an unsubscribe link must keep working. Rotating the
 * salts invalidates the links of e-mails already sent; newer e-mails carry new ones.
 */
final class UnsubscribeLinks
{
    /** Query argument of the profile id. */
    public const PROFILE_ARG = 'quelora_unsubscribe';

    /** Query argument of the signature. */
    public const SIGNATURE_ARG = 'quelora_sig';

    /**
     * Context of the key derivation and of the signed message; a new version invalidates every link.
     */
    private const CONTEXT = 'quelora-comments|email-unsubscribe|v1';

    /** @var Closure(): string */
    private Closure $secret;

    /** @var Closure(): string */
    private Closure $baseUrl;

    /**
     * @param Closure(): string $secret  The site secret the key is derived from.
     * @param Closure(): string $baseUrl The page that answers the link (the site's home URL).
     */
    public function __construct(Closure $secret, Closure $baseUrl)
    {
        $this->secret = $secret;
        $this->baseUrl = $baseUrl;
    }

    /**
     * The link for a profile.
     */
    public function url(string $profileId): string
    {
        $base = ($this->baseUrl)();
        $query = http_build_query(
            [self::PROFILE_ARG => $profileId, self::SIGNATURE_ARG => $this->signature($profileId)],
            '',
            '&',
            PHP_QUERY_RFC3986
        );

        return $base . (str_contains($base, '?') ? '&' : '?') . $query;
    }

    /**
     * Whether the signature is the one of this profile id, compared in constant time.
     */
    public function verify(string $profileId, string $signature): bool
    {
        if ('' === $profileId || '' === $signature) {
            return false;
        }

        return hash_equals($this->signature($profileId), $signature);
    }

    /**
     * The base64url HMAC-SHA256 of the profile id.
     */
    private function signature(string $profileId): string
    {
        $key = hash_hmac('sha256', self::CONTEXT, ($this->secret)(), true);

        return Base64Url::encode(hash_hmac('sha256', self::CONTEXT . '|' . $profileId, $key, true));
    }
}
