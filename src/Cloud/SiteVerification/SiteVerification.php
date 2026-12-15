<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\SiteVerification;

use Closure;
use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * The proof that the site's owner controls its address (decision D156, the portal's ADR 0058, bridge contract point
 * 21): a token the Quelora portal hands out, which the site publishes for the portal to fetch
 * (SiteVerificationProof).
 *
 * Two tokens may be held at once, in `quelora_comments_site_verification`:
 *
 * - **pasted**: the token an administrator pasted on the Cloud tab, the path of a site whose `cid` has no tenant in
 *   the cloud yet (the site holds no site key then). Only someone with wp-admin can publish it, which is the proof.
 *   Served for PASTED_TTL seconds from the moment it was saved, or until it is removed.
 * - **relayed**: the token the cloud relays for an existing tenant (SiteClaimRelay), for example to prove the address
 *   again after a change of domain. Served until its `expiresAt`, or until the cloud says no claim is pending.
 *
 * A live relayed token wins over a pasted one. Neither is a secret: both are public by design and are not personal
 * data; they are still never logged.
 *
 * The option exists only while it holds a live token, and is autoloaded then: a write keeps only the live entries and
 * deletes the option when none is left, and a read that finds only dead entries deletes it. So the front page reads
 * it from the autoloaded options, and a site without a token pays no query for it (SiteVerificationProof::onHead()).
 */
final class SiteVerification
{
    /** A token: base64url without padding, 22 to 64 characters (the portal draws 32 random bytes). */
    public const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{22,64}$/D';

    /** How long a pasted token is served: 30 days. */
    public const PASTED_TTL = 30 * 86400;

    /** The longest a relayed token is served, whatever its `expiresAt` says (the contract's limit, 30 days). */
    public const RELAYED_MAX_TTL = 30 * 86400;

    public const SOURCE_PASTED = 'pasted';

    public const SOURCE_RELAYED = 'relayed';

    /** @var Closure(): int */
    private Closure $clock;

    /**
     * @param OptionStore    $options The site's options.
     * @param Closure(): int $clock   Returns the current Unix time.
     */
    public function __construct(private OptionStore $options, Closure $clock)
    {
        $this->clock = $clock;
    }

    /**
     * Whether a value is a token.
     */
    public static function isToken(mixed $value): bool
    {
        return is_string($value) && 1 === preg_match(self::TOKEN_PATTERN, $value);
    }

    /**
     * Stores the token an administrator pasted, replacing any earlier one; served for PASTED_TTL from now.
     *
     * @throws InvalidArgumentException When it is not a token (callers validate first).
     */
    public function paste(string $token): void
    {
        if (!self::isToken($token)) {
            throw new InvalidArgumentException('Not a site verification token.');
        }
        $this->write(['pasted' => ['token' => $token, 'savedAt' => ($this->clock)()]] + $this->stored());
    }

    /**
     * Removes the pasted token; a relayed one stays.
     */
    public function removePasted(): void
    {
        $stored = $this->stored();
        unset($stored['pasted']);
        $this->write($stored);
    }

    /**
     * Stores the token the cloud relayed, served until `$expiresAt` (at most RELAYED_MAX_TTL from now).
     *
     * @param string $token     The token.
     * @param int    $expiresAt Unix time the claim expires.
     * @throws InvalidArgumentException When it is not a token (callers validate first).
     */
    public function relay(string $token, int $expiresAt): void
    {
        if (!self::isToken($token)) {
            throw new InvalidArgumentException('Not a site verification token.');
        }
        $now = ($this->clock)();
        $expiresAt = min($expiresAt, $now + self::RELAYED_MAX_TTL);
        if ($expiresAt <= $now) {
            $this->forgetRelayed();

            return;
        }
        $this->write(['relayed' => ['token' => $token, 'expiresAt' => $expiresAt]] + $this->stored());
    }

    /**
     * Forgets the relayed token: the cloud has no pending claim, or no longer answers for this site.
     */
    public function forgetRelayed(): void
    {
        $stored = $this->stored();
        if (!array_key_exists('relayed', $stored)) {
            return;
        }
        unset($stored['relayed']);
        $this->write($stored);
    }

    /**
     * The token served now, or null when none is: the relayed one while it lives, else the pasted one while it lives.
     *
     * @return array{token: string, source: string, expiresAt: int}|null
     */
    public function active(): ?array
    {
        $stored = $this->stored();
        $tokens = $this->tokens($stored);
        if ([] !== $stored && [] === $tokens) {
            $this->forgetDead();
        }

        return $tokens[self::SOURCE_RELAYED] ?? $tokens[self::SOURCE_PASTED] ?? null;
    }

    /**
     * What the Cloud tab shows: the token served now and where it comes from, and each live token with its expiry.
     *
     * @return array{status: string, token: string|null, expiresAt: int|null,
     *               pasted: array{token: string, savedAt: int, expiresAt: int}|null,
     *               relayed: array{token: string, expiresAt: int}|null}
     */
    public function describe(): array
    {
        $tokens = $this->tokens($this->stored());
        $active = $this->active();
        $pasted = $tokens[self::SOURCE_PASTED] ?? null;
        $relayed = $tokens[self::SOURCE_RELAYED] ?? null;

        return [
            'status' => null === $active ? 'none' : $active['source'],
            'token' => $active['token'] ?? null,
            'expiresAt' => $active['expiresAt'] ?? null,
            'pasted' => null === $pasted ? null : [
                'token' => $pasted['token'],
                'savedAt' => $pasted['expiresAt'] - self::PASTED_TTL,
                'expiresAt' => $pasted['expiresAt'],
            ],
            'relayed' => null === $relayed
                ? null
                : ['token' => $relayed['token'], 'expiresAt' => $relayed['expiresAt']],
        ];
    }

    /**
     * The live tokens of the stored entries, by source (the entry's key); an expired or malformed entry is left out.
     *
     * @param array<string, mixed> $stored
     * @return array<string, array{token: string, source: string, expiresAt: int}>
     */
    private function tokens(array $stored): array
    {
        $now = ($this->clock)();
        $tokens = [];
        $relayed = $stored['relayed'] ?? null;
        if (
            is_array($relayed) && self::isToken($relayed['token'] ?? null) && is_int($relayed['expiresAt'] ?? null)
            && $relayed['expiresAt'] > $now
        ) {
            $tokens[self::SOURCE_RELAYED] = [
                'token' => (string) $relayed['token'],
                'source' => self::SOURCE_RELAYED,
                'expiresAt' => $relayed['expiresAt'],
            ];
        }
        $pasted = $stored['pasted'] ?? null;
        if (is_array($pasted) && self::isToken($pasted['token'] ?? null) && is_int($pasted['savedAt'] ?? null)) {
            $expiresAt = $pasted['savedAt'] + self::PASTED_TTL;
            if ($expiresAt > $now) {
                $tokens[self::SOURCE_PASTED] = [
                    'token' => (string) $pasted['token'],
                    'source' => self::SOURCE_PASTED,
                    'expiresAt' => $expiresAt,
                ];
            }
        }

        return $tokens;
    }

    /**
     * The stored entries.
     *
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        $value = $this->options->get(OptionNames::SITE_VERIFICATION);

        return is_array($value) ? $value : [];
    }

    /**
     * Deletes the option, which holds entries but no live token: they expired. It is read again first, so that a
     * token written since the first read stays.
     */
    private function forgetDead(): void
    {
        $this->options->forget(OptionNames::SITE_VERIFICATION);
        $stored = $this->stored();
        if ([] !== $stored && [] === $this->tokens($stored)) {
            $this->options->delete(OptionNames::SITE_VERIFICATION);
        }
    }

    /**
     * Writes the live entries, autoloaded (the front page reads them); removes the option when none is left.
     *
     * @param array<string, mixed> $stored
     */
    private function write(array $stored): void
    {
        $stored = array_intersect_key($stored, $this->tokens($stored));
        if ([] === $stored) {
            $this->options->delete(OptionNames::SITE_VERIFICATION);

            return;
        }
        $this->options->set(OptionNames::SITE_VERIFICATION, $stored, true);
    }
}
