<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Http;

use Closure;
use Quelora\Comments\Cloud\Connection\SiteKey;
use Quelora\Comments\Domain\Identity\HmacJwt;
use Quelora\Comments\Infrastructure\Crypto\Secret;

/**
 * The bearer tokens of cloud requests (specs/cloud-mode.md §4.2): one HS256 token per request, valid 60 seconds,
 * claims `iss` (the site's home URL), `aud` (`quelora-dashboard-api`), `cid`, `iat`, `exp` and a random `jti`.
 *
 * - With a site key (C1, decision D94): signed with the key's secret, header `kid` = the key id. The secret never
 *   travels.
 * - The integration token: the same claims signed with the widget secret and no `kid`. The cloud's integration
 *   config route accepts it today (`ref/quelora-dashboard-api/middlewares/integrationAuthMiddleware.js`, which checks
 *   the signature and `exp` only); for other routes it is the development stopgap of D94 ("C1-min").
 */
final class CloudSigner
{
    public const AUDIENCE = 'quelora-dashboard-api';

    /** Seconds a request token lives. */
    public const TTL = 60;

    /** @var Closure(): int */
    private Closure $clock;

    /** @var Closure(): string */
    private Closure $issuer;

    /** @var Closure(int): string */
    private Closure $randomBytes;

    /**
     * @param Closure(): int            $clock       Returns the current Unix time.
     * @param Closure(): string         $issuer      Returns the site's home URL.
     * @param (Closure(int): string)|null $randomBytes Cryptographic random source; random_bytes() when null.
     */
    public function __construct(Closure $clock, Closure $issuer, ?Closure $randomBytes = null)
    {
        $this->clock = $clock;
        $this->issuer = $issuer;
        $this->randomBytes = $randomBytes ?? static fn (int $length): string => random_bytes(max(1, $length));
    }

    /**
     * A token signed with the site key.
     */
    public function siteKey(SiteKey $key, string $cid): string
    {
        return HmacJwt::encode($this->claims($cid), $key->secret, ['kid' => $key->keyId]);
    }

    /**
     * A token signed with the widget secret (no `kid`).
     */
    public function integration(Secret $widgetSecret, string $cid): string
    {
        return HmacJwt::encode($this->claims($cid), $widgetSecret);
    }

    /**
     * A widget token for the connection test's token round-trip (C4 `widgetToken`): signed with the widget secret like
     * the tokens of signed-in users (stage 5.3), for a synthetic author that names no user.
     */
    public function testWidgetToken(Secret $widgetSecret, string $cid): string
    {
        $now = ($this->clock)();
        $author = hash('sha256', 'quelora-connection-test');

        return HmacJwt::encode([
            'iss' => ($this->issuer)(),
            'sub' => $author,
            'author' => $author,
            'cid' => $cid,
            'iat' => $now,
            'exp' => $now + self::TTL,
        ], $widgetSecret);
    }

    /**
     * The claims of a request token.
     *
     * @return array<string, mixed>
     */
    private function claims(string $cid): array
    {
        $now = ($this->clock)();

        return [
            'iss' => ($this->issuer)(),
            'aud' => self::AUDIENCE,
            'cid' => $cid,
            'iat' => $now,
            'exp' => $now + self::TTL,
            'jti' => bin2hex(($this->randomBytes)(16)),
        ];
    }
}
