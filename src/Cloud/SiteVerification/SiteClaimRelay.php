<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\SiteVerification;

use DateTimeImmutable;
use Exception;
use Quelora\Comments\Cloud\Http\CloudClient;
use Quelora\Comments\Cloud\Http\CloudFailure;

/**
 * Reads the site claim the Quelora portal left with the cloud for an existing tenant (decision D156, bridge contract
 * point 21): `GET /client/{cid}/v1/integration/site-verification`, signed with the site key, which answers
 * `{"success": true, "pending": true, "token", "expiresAt"}` while a claim lives and `{"success": true,
 * "pending": false}` otherwise. Only Test connection reads it (ConnectionTest), and only when whoami did not say that
 * no claim is pending (`tenant.siteClaimPending`): there is no polling.
 *
 * - pending, with a token and a future `expiresAt`: the token is relayed (SiteVerification::relay()) and served;
 * - not pending: the relayed token is forgotten;
 * - the key refused (401 `site_key_*`, 403 of scope or of another `cid`): the relayed token is forgotten too, since
 *   the site can no longer tell whether the claim is still its own;
 * - the cloud unreachable, a route the cloud does not have yet, or an answer that is not the contract's: nothing
 *   changes; a relayed token still stops at its own `expiresAt`.
 *
 * A pasted token is never touched. The token is never logged; CloudClient records only the route.
 */
final class SiteClaimRelay
{
    public const PENDING = 'pending';

    public const NOT_PENDING = 'not_pending';

    public const REFUSED = 'refused';

    public const FAILED = 'failed';

    /** An ISO-8601 date and time with `Z` or an offset, as the contract sends `expiresAt`. */
    private const ISO_8601 = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,9})?)?(Z|[+-]\d{2}:?\d{2})$/D';

    /**
     * @param SiteVerification $verification The tokens.
     */
    public function __construct(private SiteVerification $verification)
    {
    }

    /**
     * Reads the claim and keeps or forgets the relayed token.
     *
     * @param CloudClient $client  The client of the saved connection.
     * @param string      $cidPath `/client/{cid}/v1/integration`.
     * @return string PENDING, NOT_PENDING, REFUSED or FAILED.
     */
    public function refresh(CloudClient $client, string $cidPath): string
    {
        try {
            $answer = $client->dashboard(
                'GET',
                $cidPath . '/site-verification',
                null,
                [],
                CloudClient::AUTH_SITE_KEY,
                CloudClient::READ_TIMEOUT
            )->body;
        } catch (CloudFailure $failure) {
            $foreign = CloudFailure::REFUSED === $failure->kind && 403 === $failure->status;
            if (CloudFailure::AUTH === $failure->kind || $foreign) {
                $this->verification->forgetRelayed();

                return self::REFUSED;
            }

            return self::FAILED;
        }

        return $this->apply($answer);
    }

    /**
     * Forgets the relayed token: whoami said no claim is pending (`tenant.siteClaimPending: false`).
     */
    public function notPending(): void
    {
        $this->verification->forgetRelayed();
    }

    /**
     * Applies an answer of the route.
     *
     * @param array<mixed> $answer
     * @return string PENDING, NOT_PENDING or FAILED.
     */
    public function apply(array $answer): string
    {
        $pending = $answer['pending'] ?? null;
        if (false === $pending) {
            $this->verification->forgetRelayed();

            return self::NOT_PENDING;
        }
        $token = $answer['token'] ?? null;
        $expiresAt = self::time($answer['expiresAt'] ?? null);
        if (true !== $pending || !is_string($token) || !SiteVerification::isToken($token) || null === $expiresAt) {
            return self::FAILED;
        }
        $this->verification->relay($token, $expiresAt);

        return self::PENDING;
    }

    /**
     * The Unix time of an ISO-8601 date and time with `Z` or an offset; null for anything else.
     */
    private static function time(mixed $value): ?int
    {
        if (!is_string($value) || 1 !== preg_match(self::ISO_8601, $value)) {
            return null;
        }
        try {
            return (new DateTimeImmutable($value))->getTimestamp();
        } catch (Exception) {
            return null;
        }
    }
}
