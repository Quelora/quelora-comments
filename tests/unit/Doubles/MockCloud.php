<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Cloud\Http\CloudSigner;
use Quelora\Comments\Domain\Identity\Base64Url;
use Quelora\Comments\Domain\Identity\HmacJwt;
use Quelora\Comments\Domain\Identity\InvalidToken;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteFailure;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteResponse;

/**
 * Quelora Cloud as the plugin sees it (specs/cloud-mode.md §9): a dashboard API and a public API on two synthetic
 * hosts, answering with the reference stack's shapes and status codes, and, where the item is switched on, with the
 * cloud-side contract of §7 that does not exist yet:
 *
 * - today: the integration config with an integration token (`integrationAuthMiddleware.js`: 403 for a wrong
 *   signature or an unknown `cid`, 401 for an expired token), the sync-guarded `/client/{cid}/v1/*` that answers 403
 *   to anything but the raw widget secret, and the public `/health` whose CORS headers follow the client's allowed
 *   origins (a refused origin gets a 500 without them, `dynamicCorsConfig.js`);
 * - C1 (`withSiteKeys()`): site keys signed as §4.2 says, the widget secret route, key errors with `site_key_*` codes;
 * - C3 (`withIntegrationAdditions()`): the integration config accepts the site key and adds `publicApiUrl`,
 *   `dashboardApiUrl`, `apiVersion` and `capabilities`;
 * - C4 (`withWhoami()`): whoami, which verifies an optional widget token and reports `tenant.siteClaimPending`, and
 *   the site verification route of bridge contract point 21, which serves `$siteClaim`;
 * - the sync routes with a site key (C1): nodes and profiles batch-upsert, which keep what they receive (`$nodes` by
 *   `entity`, `$profiles` by `author`; an existing profile unchanged, as today, or updated with `withProfileUpdates()`,
 *   C6), and the trash and restore of a synced post (P4, P5, C7) by its state; the profile erasure of C6
 *   (`withProfileErase()`), a 404 otherwise, as the cloud answers today; `revokeKey()` makes the key's next calls
 *   `site_key_revoked`;
 * - the admin routes of the adapter (MockCloudAdmin), with a site key (C1) or, with `withIntegrationAdmin()`, the
 *   integration token of the development stopgap (C1-min); today's cloud answers them 401 to both, as
 *   `adminAuthMiddleware.js` answers anything but a dashboard user's token;
 * - the migration routes of the self-service move (MockCloudMigration), with a site key (C1).
 *
 * Every request is recorded; any other host fails as an unknown host would. Nothing reaches the network, and every
 * key and secret here is synthetic.
 */
final class MockCloud implements RemoteHttp
{
    public const DASHBOARD = 'https://cloud-dashboard-api.example.test';

    public const PUBLIC_API = 'https://cloud-api.example.test';

    public const CID = 'QU-MOCKCLD1-TEST1';

    public const WIDGET_SECRET = 'synthetic-mock-cloud-widget-secret';

    public const KEY_ID = 'mock-key-0001';

    /** 32 bytes of 0x5a, base64url. */
    public const KEY_SECRET = 'WlpaWlpaWlpaWlpaWlpaWlpaWlpaWlpaWlpaWlpaWlo';

    /** A provider key held in the client's encrypted config; must never reach a response of the plugin. */
    public const PROVIDER_KEY = 'synthetic-mock-cloud-provider-key';

    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string|null,
     *              timeout: float, publicOnly: bool}> */
    public array $requests = [];

    /** @var list<string> */
    public array $allowedOrigins = ['https://site.example.test'];

    /** @var array<string, array<mixed>> Profiles received by the profiles batch-upsert, by `author`. */
    public array $profiles = [];

    /** @var array<string, array<mixed>> Posts received by the nodes batch-upsert, by `entity`, with `status`. */
    public array $nodes = [];

    /** @var array<string, string> Profiles erased (C6), author => mode. */
    public array $erased = [];

    /** Pages of an erasure before the cloud answers `done`. */
    public int $erasePages = 1;

    /** @var array{items_retained?: bool, messages?: list<mixed>} What the erase route adds to its answer. */
    public array $eraseAnswer = [];

    /** @var array<string, list<array<mixed>>> Items of the C6 export, by `author`, one page each. */
    public array $exports = [];

    /**
     * Public thread bodies of synced posts, by `entity`; an active post without one has an empty thread.
     *
     * @var array<string, array<mixed>>
     */
    public array $threads = [];

    /** @var array<string, string> Public API answers to replace, by path: a status and a raw body. */
    public array $publicOutage = [];

    /**
     * Members added to the integration config's `capabilities` (the plan's `modules` and `limits`, contract v1 §6).
     *
     * @var array<string, mixed>
     */
    public array $capabilityExtras = [];

    /**
     * Whether the tenant is suspended (bridge contract v1 §4): the sync and admin routes and the public API answer
     * 403 `tenant_suspended`; whoami (with `tenant.status`), the integration config and secret and the personal data
     * export stay open.
     */
    public bool $suspended = false;

    /**
     * Whether the tenant is read-only (its plan ended, bridge contract v1 §7 item 18): every route answers as usual,
     * whoami reports `tenant.status: "read_only"`, and the public API refuses only new comments and replies with 403
     * `tenant_read_only`. A suspension wins.
     */
    public bool $readOnly = false;

    /**
     * The site claim the portal left for the tenant (bridge contract point 21): `token` and `expiresAt` (ISO-8601);
     * null for none. whoami reports `tenant.siteClaimPending` from it, and the site verification route serves it.
     *
     * @var array{token: string, expiresAt: string}|null
     */
    public ?array $siteClaim = null;

    /** Whether whoami leaves out `tenant.siteClaimPending`, as a cloud before contract point 21. */
    public bool $whoamiWithoutSiteClaim = false;

    /** @var array{0: int, 1: array<mixed>}|null Status and body the site verification route answers instead. */
    public ?array $siteClaimFailure = null;

    /** Whether the integration config reports `capabilities.privacy` (C3, C12). */
    private bool $privacyCapability = true;

    private bool $c6Updates = false;

    private bool $c6Erase = false;

    private bool $revoked = false;

    /** @var array<string, string> Site keys: id => secret. */
    private array $siteKeys = [];

    /** The `cid` the admin routes and the site keys are for. */
    public string $cid = self::CID;

    /** The dashboard API's admin routes. */
    public MockCloudAdmin $admin;

    /** The migration routes (§7 "Migration upload" and "Migration download"), with the site key. */
    public MockCloudMigration $migration;

    private bool $c1Min = false;

    private bool $c1 = false;

    private bool $c3 = false;

    private bool $c4 = false;

    private bool $secretRoute = true;

    /** Status and body that every dashboard request gets instead, when set. */
    private ?RemoteResponse $outage = null;

    private ?string $transportFailure = null;

    public function __construct(public int $now = 1800000000, public string $widgetSecret = self::WIDGET_SECRET)
    {
        $this->admin = new MockCloudAdmin(self::CID);
        $this->migration = new MockCloudMigration(self::CID, $now);
    }

    /**
     * Serves the client of another `cid` (the site's own, in the integration tests).
     */
    public function forSite(string $cid): self
    {
        $this->cid = $cid;
        $this->admin->cid = $cid;
        $this->migration->cid = $cid;

        return $this;
    }

    /**
     * Turns on C1-min: the admin routes also accept the integration token (the development stopgap, D94).
     */
    public function withIntegrationAdmin(): self
    {
        $this->c1Min = true;

        return $this;
    }

    /**
     * A connection string of the older plugin for this cloud (dashboard API URL, by default).
     */
    public static function legacyString(string $url = self::DASHBOARD, string $secret = self::WIDGET_SECRET): string
    {
        return $url . ':' . self::CID . ':' . $secret;
    }

    /**
     * A version 2 connection string for this cloud.
     */
    public static function v2String(string $keySecret = self::KEY_SECRET, string $cid = self::CID): string
    {
        return 'quelora://cloud-dashboard-api.example.test/' . $cid . '?k=' . self::KEY_ID . '.' . $keySecret;
    }

    /**
     * Turns on C1 with the mock's key.
     */
    public function withSiteKeys(): self
    {
        $this->c1 = true;
        $this->siteKeys[self::KEY_ID] = self::KEY_SECRET;

        return $this;
    }

    /**
     * Turns on the C3 additions.
     */
    public function withIntegrationAdditions(): self
    {
        $this->c3 = true;

        return $this;
    }

    /**
     * Turns on C4.
     */
    public function withWhoami(): self
    {
        $this->c4 = true;

        return $this;
    }

    /**
     * C1 without its widget secret route.
     */
    public function withoutSecretRoute(): self
    {
        $this->secretRoute = false;

        return $this;
    }

    /**
     * C6: the profiles batch-upsert updates existing profiles.
     */
    public function withProfileUpdates(): self
    {
        $this->c6Updates = true;

        return $this;
    }

    /**
     * C6: the profile erase route.
     */
    public function withProfileErase(): self
    {
        $this->c6Erase = true;

        return $this;
    }

    /**
     * The integration config no longer reports the export and erasure of personal data (`capabilities.privacy`).
     */
    public function withoutPrivacy(): self
    {
        $this->privacyCapability = false;

        return $this;
    }

    /**
     * The site key is revoked from now on (or valid again, as a new key would be).
     */
    public function revokeKey(bool $revoked = true): self
    {
        $this->revoked = $revoked;

        return $this;
    }

    /**
     * Every answer is normal again.
     */
    public function recover(): self
    {
        $this->outage = null;
        $this->transportFailure = null;

        return $this;
    }

    /**
     * Every item of §7 that 5.1 uses: C1, C3 and C4.
     */
    public function complete(): self
    {
        return $this->withSiteKeys()->withIntegrationAdditions()->withWhoami();
    }

    /**
     * Every dashboard request gets this answer from now on.
     *
     * @param array<string, string> $headers
     */
    public function failWith(int $status, string $body, array $headers = []): self
    {
        $this->outage = new RemoteResponse($status, $body, $headers);

        return $this;
    }

    /**
     * Every request fails in transport with this message from now on.
     */
    public function unreachable(string $message = 'cURL error 28: Operation timed out after 10001 milliseconds'): self
    {
        $this->transportFailure = $message;

        return $this;
    }

    /**
     * {@inheritDoc}
     */
    public function postJson(string $url, array $headers, array $body, float $timeout): RemoteResponse
    {
        return $this->request('POST', $url, $headers, (string) json_encode($body), $timeout, false);
    }

    /**
     * {@inheritDoc}
     */
    public function postForm(string $url, array $fields, float $timeout): RemoteResponse
    {
        return $this->request('POST', $url, [], http_build_query($fields), $timeout, false);
    }

    /**
     * {@inheritDoc}
     */
    public function get(string $url, array $headers, float $timeout): RemoteResponse
    {
        return $this->request('GET', $url, $headers, null, $timeout, true);
    }

    /**
     * {@inheritDoc}
     */
    public function request(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        float $timeout,
        bool $publicOnly
    ): RemoteResponse {
        $this->requests[] = compact('method', 'url', 'headers', 'body', 'timeout', 'publicOnly');
        if (null !== $this->transportFailure) {
            throw new RemoteFailure('http_request_failed: ' . $this->transportFailure);
        }
        $headers = array_change_key_case($headers, CASE_LOWER);
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (str_starts_with($url, self::DASHBOARD . '/')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            return $this->outage ?? $this->dashboard($method, $path, $headers, $body, $query);
        }
        if (str_starts_with($url, self::PUBLIC_API . '/')) {
            return $this->publicApi($method, $path, $headers);
        }

        throw new RemoteFailure('http_request_failed: cURL error 6: Could not resolve host');
    }

    /**
     * The requests to a path.
     *
     * @return list<array{method: string, url: string, headers: array<string, string>, body: string|null,
     *              timeout: float, publicOnly: bool}>
     */
    public function requestsTo(string $path): array
    {
        return array_values(array_filter(
            $this->requests,
            static fn (array $request): bool => str_ends_with((string) parse_url($request['url'], PHP_URL_PATH), $path)
        ));
    }

    /**
     * @param array<string, string> $headers Lower-case names.
     * @param array<mixed>          $query
     */
    private function dashboard(
        string $method,
        string $path,
        array $headers,
        ?string $body,
        array $query
    ): RemoteResponse {
        $base = '/client/' . $this->cid . '/v1/integration/';
        if ($this->c1 && 1 === preg_match('#^/client/[^/]+/migration/#', $path)) {
            return $this->withKey($headers, fn (): RemoteResponse => $this->migration->answer(
                $method,
                $path,
                $query,
                $headers,
                $body,
                $this->suspended,
                $this->readOnly
            ) ?? new RemoteResponse(404, '<!DOCTYPE html><pre>Cannot ' . $method . ' ' . $path . '</pre>'));
        }
        if ($this->suspended && !$this->openWhileSuspended($method, $path)) {
            return self::suspendedAnswer();
        }
        if (1 === preg_match('#^/client/([^/]+)/v1/integration/config$#', $path, $match) && 'POST' === $method) {
            return $this->integrationConfig($match[1], $headers);
        }
        if ($base . 'secret' === $path && 'POST' === $method) {
            return $this->c1 && $this->secretRoute ? $this->withKey($headers, fn (): RemoteResponse => self::json(200, [
                'success' => true,
                'jwtSecret' => $this->widgetSecret,
                'rotatedAt' => '2026-12-01T00:00:00.000Z',
            ])) : $this->syncGuard($headers);
        }
        if ($base . 'whoami' === $path && 'POST' === $method) {
            return $this->c4 ? $this->withKey($headers, fn (): RemoteResponse => $this->whoami($body))
                : $this->syncGuard($headers);
        }
        if ($base . 'site-verification' === $path && 'GET' === $method) {
            return $this->c4 ? $this->withKey($headers, fn (): RemoteResponse => $this->siteClaimAnswer())
                : $this->syncGuard($headers);
        }
        $decoded = null === $body ? null : json_decode($body, true);
        if ('/client/' . $this->cid . '/v1/profiles/batch-upsert' === $path && 'POST' === $method) {
            return $this->c1 ? $this->withKey($headers, fn (): RemoteResponse => $this->profilesUpsert($decoded))
                : $this->syncGuard($headers);
        }
        if ('/client/' . $this->cid . '/v1/nodes/batch-upsert' === $path && 'POST' === $method) {
            return $this->c1 ? $this->withKey($headers, fn (): RemoteResponse => $this->nodesUpsert($decoded))
                : $this->syncGuard($headers);
        }
        $erase = '#^/client/' . preg_quote($this->cid, '#') . '/v1/profiles/([0-9a-f]{64})/(erase|export)$#';
        if (1 === preg_match($erase, $path, $match) && 'POST' === $method && $this->c1) {
            return $this->withKey($headers, fn (): RemoteResponse => $this->c6Erase
                ? ('erase' === $match[2] ? $this->erase($match[1], $decoded) : $this->export($match[1], $decoded))
                : new RemoteResponse(404, '<!DOCTYPE html><pre>Cannot POST ' . $path . '</pre>'));
        }
        $entity = is_array($decoded) && is_string($decoded['entity'] ?? null) ? $decoded['entity'] : '';
        $statusRoute = in_array($path, ['/client/trash', '/client/restore'], true);
        if ('PATCH' === $method && $statusRoute && isset($this->nodes[$entity])) {
            return $this->asAdmin($headers, fn (): RemoteResponse => $this->postStatus($path, $entity, $decoded));
        }
        $admin = fn (): RemoteResponse => $this->admin->answer(
            $method,
            $path,
            $query,
            is_array($decoded) ? $decoded : null
        ) ?? new RemoteResponse(404, '<!DOCTYPE html><pre>Cannot ' . $method . ' ' . $path . '</pre>');
        if (!str_contains($path, '/v1/')) {
            return $this->asAdmin($headers, $admin);
        }

        return new RemoteResponse(404, '<!DOCTYPE html><pre>Cannot ' . $method . ' ' . $path . '</pre>');
    }

    /**
     * The routes a suspended tenant keeps (contract v1 §4): whoami, the integration config and secret, the export,
     * and the site verification route (contract point 21).
     */
    private function openWhileSuspended(string $method, string $path): bool
    {
        if ('GET' === $method) {
            return 1 === preg_match('#^/client/[^/]+/v1/integration/site-verification$#', $path);
        }

        return 'POST' === $method && (
            1 === preg_match('#^/client/[^/]+/v1/integration/(config|secret|whoami)$#', $path)
            || 1 === preg_match('#^/client/[^/]+/v1/profiles/[0-9a-f]{64}/export$#', $path)
        );
    }

    /**
     * The refusal of a suspended tenant's request.
     */
    private static function suspendedAnswer(): RemoteResponse
    {
        return self::json(403, [
            'success' => false,
            'code' => 'tenant_suspended',
            'message' => 'This site is suspended.',
        ]);
    }

    /**
     * @param array<string, string> $headers
     */
    private function integrationConfig(string $cid, array $headers): RemoteResponse
    {
        if ($this->cid !== $cid) {
            return self::json(403, [
                'success' => false,
                'message' => 'Forbidden: Client has no Integration Secret configured',
            ]);
        }
        $token = self::bearer($headers);
        $kid = self::kid($token);
        if (null !== $kid) {
            if (!$this->c3) {
                // Today's route verifies every token with the widget secret.
                return self::json(403, ['success' => false, 'message' => 'Forbidden: Invalid Integration Secret']);
            }

            return $this->withKey($headers, fn (): RemoteResponse => $this->configAnswer());
        }
        try {
            $claims = HmacJwt::decode((string) $token, Secret::of($this->widgetSecret));
        } catch (InvalidToken) {
            return self::json(403, ['success' => false, 'message' => 'Forbidden: Invalid Integration Secret']);
        }
        if (!is_int($claims['exp'] ?? null) || $claims['exp'] <= $this->now) {
            return self::json(401, ['success' => false, 'message' => 'Unauthorized: Integration token has expired']);
        }

        return $this->configAnswer();
    }

    private function configAnswer(): RemoteResponse
    {
        $answer = [
            'config' => [
                'cid' => $this->cid,
                'apiUrl' => self::PUBLIC_API,
                'siteUrl' => 'https://site.example.test',
                'login' => ['queloraSession' => false, 'loginUrl' => '', 'logoutUrl' => '', 'registrationUrl' => ''],
                'comments' => ['allowGif' => false],
            ],
            'apiUrl' => self::PUBLIC_API,
            'dashboardUrl' => 'https://cloud-dashboard.example.test',
        ];
        if ($this->c3) {
            $answer += [
                'publicApiUrl' => self::PUBLIC_API,
                'dashboardApiUrl' => self::DASHBOARD,
                'apiVersion' => '1',
                'capabilities' => [
                    'push' => false,
                    'sse' => false,
                    'privacy' => $this->privacyCapability,
                    'enterpriseModules' => [],
                ] + $this->capabilityExtras,
            ];
        }

        return self::json(200, $answer);
    }

    private function whoami(?string $body): RemoteResponse
    {
        $request = json_decode((string) $body, true);
        $answer = [
            'success' => true,
            'cid' => $this->cid,
            'keyId' => self::KEY_ID,
            'scopes' => ['admin', 'sync', 'config'],
            'tenant' => [
                'description' => 'Mock site',
                'siteUrl' => 'https://site.example.test',
                'status' => $this->suspended ? 'suspended' : ($this->readOnly ? 'read_only' : 'active'),
            ] + ($this->whoamiWithoutSiteClaim ? [] : ['siteClaimPending' => null !== $this->siteClaim]),
            'apiVersion' => '1',
            'serverTime' => '2027-01-15T08:00:00.000Z',
        ];
        if (is_array($request) && is_string($request['widgetToken'] ?? null)) {
            try {
                $claims = HmacJwt::decode($request['widgetToken'], Secret::of($this->widgetSecret));
                $answer['widgetToken'] = ['valid' => true, 'author' => $claims['author'] ?? null];
            } catch (InvalidToken) {
                $answer['widgetToken'] = ['valid' => false];
            }
        }

        return self::json(200, $answer);
    }

    /**
     * The site verification route (bridge contract point 21): the live claim, or `pending: false`.
     */
    private function siteClaimAnswer(): RemoteResponse
    {
        if (null !== $this->siteClaimFailure) {
            return self::json($this->siteClaimFailure[0], $this->siteClaimFailure[1]);
        }
        if (null === $this->siteClaim) {
            return self::json(200, ['success' => true, 'pending' => false]);
        }

        return self::json(200, ['success' => true, 'pending' => true] + $this->siteClaim);
    }

    /**
     * Runs an admin route's answer for a site credential: a site key (C1), or the integration token where C1-min is
     * on. Anything else gets today's `adminAuthMiddleware.js` answer, a 401.
     *
     * @param array<string, string>      $headers
     * @param \Closure(): RemoteResponse $answer
     */
    private function asAdmin(array $headers, \Closure $answer): RemoteResponse
    {
        $token = self::bearer($headers);
        if ($this->c1 && null !== self::kid($token)) {
            return $this->withKey($headers, $answer);
        }
        if ($this->c1Min && null !== $token) {
            try {
                $claims = HmacJwt::decode($token, Secret::of($this->widgetSecret));
                if (($claims['exp'] ?? 0) > $this->now && $this->cid === ($claims['cid'] ?? null)) {
                    return $answer();
                }
            } catch (InvalidToken) {
                // Falls through to the refusal.
            }
        }

        return self::json(401, ['message' => 'Invalid token payload.']);
    }

    /**
     * Runs the answer when the request carries a valid site key token for this `cid`.
     *
     * @param array<string, string>         $headers
     * @param \Closure(): RemoteResponse    $answer
     */
    private function withKey(array $headers, \Closure $answer): RemoteResponse
    {
        $token = self::bearer($headers);
        $kid = self::kid($token);
        if (null === $kid || !isset($this->siteKeys[$kid])) {
            return self::json(401, ['success' => false, 'code' => 'site_key_invalid', 'message' => 'Invalid site key']);
        }
        try {
            $claims = HmacJwt::decode((string) $token, Secret::of($this->siteKeys[$kid]));
        } catch (InvalidToken) {
            return self::json(401, ['success' => false, 'code' => 'site_key_invalid', 'message' => 'Invalid site key']);
        }
        $fresh = is_int($claims['exp'] ?? null) && $claims['exp'] > $this->now
            && is_int($claims['iat'] ?? null) && $claims['exp'] - $claims['iat'] <= CloudSigner::TTL;
        if (!$fresh) {
            return self::json(401, ['success' => false, 'code' => 'site_key_expired', 'message' => 'Expired']);
        }
        if ($this->revoked) {
            return self::json(403, ['success' => false, 'code' => 'site_key_revoked', 'message' => 'Revoked']);
        }
        if (
            $this->cid !== ($claims['cid'] ?? null) || CloudSigner::AUDIENCE !== ($claims['aud'] ?? null)
            || $this->cid !== ($headers['x-client-id'] ?? null)
        ) {
            return self::json(403, ['success' => false, 'code' => 'site_key_scope', 'message' => 'Wrong client']);
        }

        return $answer();
    }

    /**
     * Profiles batch-upsert (`syncController.js` `batchUpsertProfiles`): keeps each item by `author`. A profile that
     * exists already takes the item's `picture` (`ensureProfileExists`), and with C6 (`withProfileUpdates()`) its
     * names, e-mail address and locale as `applyProfileFields` applies them: a string replaces the stored value, an
     * empty one clears it, null or absent keeps it.
     */
    private function profilesUpsert(mixed $body): RemoteResponse
    {
        $items = is_array($body) && is_array($body['items'] ?? null) ? $body['items'] : null;
        if (null === $items) {
            return self::json(400, [
                'success' => false,
                'message' => 'Payload must contain an "items" array or a root-level array',
            ]);
        }
        foreach ($items as $item) {
            if (is_array($item) && is_string($item['author'] ?? null)) {
                if (isset($this->profiles[$item['author']])) {
                    $profile = $this->profiles[$item['author']];
                    // `ensureProfileExists` sets an existing profile's picture to the item's, absent or null too.
                    $profile['picture'] = $item['picture'] ?? null;
                    if ($this->c6Updates) {
                        foreach (['given_name', 'family_name', 'email', 'locale'] as $key) {
                            if (!isset($item[$key])) {
                                continue;
                            }
                            $text = trim((string) $item[$key]);
                            if ('' === $text) {
                                unset($profile[$key]);
                            } else {
                                $profile[$key] = 'email' === $key ? strtolower($text) : $text;
                            }
                        }
                    }
                    $this->profiles[$item['author']] = $profile;
                } else {
                    $this->profiles[$item['author']] = $item;
                }
            }
        }

        return self::json(200, [
            'success' => true,
            'message' => 'Processed ' . count($items) . ' of ' . count($items) . ' profiles.',
        ]);
    }

    /**
     * Nodes batch-upsert (`syncController.js` `batchUpsertNodes`): `nodeId` hashed to the entity, fields set, a new
     * post active.
     */
    private function nodesUpsert(mixed $body): RemoteResponse
    {
        $items = is_array($body) && is_array($body['items'] ?? null) ? $body['items'] : null;
        if (null === $items) {
            return self::json(400, [
                'success' => false,
                'message' => 'Payload must contain an "items" array or a root-level array',
            ]);
        }
        $valid = 0;
        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['nodeId'])) {
                continue;
            }
            $entity = substr(hash('sha256', (string) $item['nodeId']), 0, 24);
            $this->nodes[$entity] = $item + ['status' => $this->nodes[$entity]['status'] ?? 'active'];
            ++$valid;
        }

        return self::json(200, [
            'success' => true,
            'message' => 'Processed ' . $valid . ' of ' . count($items) . ' nodes.',
        ]);
    }

    /**
     * P4 / P5 of a synced post (`clientController.js` `trashPost`, `restorePostFromTrash`): a 404 when the post is
     * not in the state the call changes.
     *
     * @param array<mixed>|null $body
     */
    private function postStatus(string $path, string $entity, ?array $body): RemoteResponse
    {
        if ($this->cid !== ($body['cid'] ?? null)) {
            return self::json(403, ['message' => 'Access denied']);
        }
        $trash = '/client/trash' === $path;
        if (($trash ? 'active' : 'trash') !== $this->nodes[$entity]['status']) {
            return self::json(404, ['message' => $trash ? 'Post not found' : 'Post not found in trash']);
        }
        $this->nodes[$entity]['status'] = $trash ? 'trash' : 'active';

        return new RemoteResponse(200, (string) json_encode(self::compress([
            'success' => true,
            'message' => $trash ? 'Post moved to trash successfully.' : 'Post successfully restored.',
            'postObject' => ['entity' => $entity, 'cid' => $this->cid],
        ])));
    }

    /**
     * The C6 erase route: `{"mode", "page"}`, `done` after `$erasePages` pages.
     */
    private function erase(string $author, mixed $body): RemoteResponse
    {
        $mode = is_array($body) ? ($body['mode'] ?? null) : null;
        $page = is_array($body) && is_int($body['page'] ?? null) ? $body['page'] : 0;
        if (!in_array($mode, ['erase', 'anonymize'], true) || $page < 1) {
            return self::json(400, ['success' => false, 'message' => 'Invalid erase request']);
        }
        $done = $page >= $this->erasePages;
        if ($done) {
            $this->erased[$author] = $mode;
        }

        return self::json(200, $this->eraseAnswer + [
            'success' => true,
            'items_removed' => true,
            'items_retained' => false,
            'messages' => [],
            'done' => $done,
        ]);
    }

    /**
     * The C6 export route: `{"page"}`, the profile's items on page 1, `done` there.
     */
    private function export(string $author, mixed $body): RemoteResponse
    {
        $page = is_array($body) && is_int($body['page'] ?? null) ? $body['page'] : 0;
        if ($page < 1) {
            return self::json(400, ['success' => false, 'message' => 'Invalid export request']);
        }

        return self::json(200, [
            'success' => true,
            'data' => 1 === $page ? ($this->exports[$author] ?? []) : [],
            'done' => true,
        ]);
    }

    /**
     * Today's `syncAuthMiddleware` on `/client/{cid}/v1/*`: only the raw widget secret passes.
     *
     * @param array<string, string> $headers
     */
    private function syncGuard(array $headers): RemoteResponse
    {
        if (self::bearer($headers) === $this->widgetSecret) {
            return new RemoteResponse(404, '<!DOCTYPE html><pre>Cannot POST</pre>');
        }

        return self::json(403, ['success' => false, 'message' => 'Forbidden: Invalid Integration Secret']);
    }

    /**
     * @param array<string, string> $headers
     */
    private function publicApi(string $method, string $path, array $headers): RemoteResponse
    {
        if ($this->suspended && '/health' !== $path) {
            return self::suspendedAnswer();
        }
        $creates = 1 === preg_match('#^/comments/[^/]+/comment(/[^/]+/reply)?$#', $path) && 'POST' === $method;
        if ($this->readOnly && $creates) {
            return self::json(403, [
                'success' => false,
                'code' => 'tenant_read_only',
                'message' => 'This site does not accept new comments',
            ]);
        }
        if (isset($this->publicOutage[$path])) {
            [$status, $body] = explode(' ', $this->publicOutage[$path], 2);

            return new RemoteResponse((int) $status, $body);
        }
        if (1 === preg_match('#^/posts/([0-9a-f]{24})/thread$#', $path, $match) && 'GET' === $method) {
            return $this->thread($match[1], $headers);
        }
        if ('/health' !== $path || 'GET' !== $method) {
            return new RemoteResponse(404, '<!DOCTYPE html><pre>Cannot ' . $method . '</pre>');
        }
        if ($this->cid !== ($headers['x-client-id'] ?? null)) {
            return self::json(400, ['error' => 'Invalid client']);
        }
        $origin = $headers['origin'] ?? null;
        if (null !== $origin && !in_array($origin, $this->allowedOrigins, true)) {
            return self::json(500, ['error' => 'Internal Server Error']);
        }
        $cors = null === $origin ? [] : [
            'Access-Control-Allow-Origin' => $origin,
            'Access-Control-Allow-Credentials' => 'true',
            'Vary' => 'Origin',
        ];

        return new RemoteResponse(200, (string) json_encode(['status' => 'ok']), $cors);
    }

    /**
     * The public thread (`postController.js` `getEntityThread`, behind `responseCompressor`): a 404 for a post the
     * cloud does not have active, otherwise the first page.
     *
     * @param array<string, string> $headers
     */
    private function thread(string $entity, array $headers): RemoteResponse
    {
        if ($this->cid !== ($headers['x-client-id'] ?? null)) {
            return self::json(400, ['error' => 'Invalid client']);
        }
        if ('active' !== ($this->nodes[$entity]['status'] ?? null)) {
            return self::json(404, ['message' => 'Post not found.']);
        }
        $body = $this->threads[$entity] ?? [
            'entity' => $entity,
            'likes' => 0,
            'shares' => 0,
            'comments' => ['total' => 0, 'hasMore' => false, 'list' => [], 'lastCommentId' => null],
        ];

        return new RemoteResponse(200, (string) json_encode(self::compress($body)));
    }

    /**
     * The bearer token of a request.
     *
     * @param array<string, string> $headers
     */
    private static function bearer(array $headers): ?string
    {
        $value = $headers['authorization'] ?? '';

        return str_starts_with($value, 'Bearer ') ? substr($value, 7) : null;
    }

    /**
     * The `kid` of a token's header, or null.
     */
    private static function kid(?string $token): ?string
    {
        $header = json_decode((string) Base64Url::decode(explode('.', (string) $token)[0]), true);

        return is_array($header) && is_string($header['kid'] ?? null) ? $header['kid'] : null;
    }

    /**
     * The reference `responseCompressor`: object keys replaced by numbers in first-seen order.
     *
     * @param array<mixed>|\stdClass $body
     * @return array{data: mixed, dictionary: object}
     */
    public static function compress(array|\stdClass $body): array
    {
        $map = [];
        $walk = static function (mixed $value) use (&$walk, &$map): mixed {
            $object = $value instanceof \stdClass;
            if ($object) {
                // Decoded without assoc: an object stays one, even when empty.
                $value = get_object_vars($value);
            }
            if (!is_array($value)) {
                return $value;
            }
            if (!$object && ([] === $value || array_keys($value) === range(0, count($value) - 1))) {
                return array_map($walk, $value);
            }
            $out = new \stdClass();
            foreach ($value as $key => $item) {
                $map[$key] ??= count($map);
                $out->{(string) $map[$key]} = $walk($item);
            }

            return $out;
        };
        $data = $walk($body);
        $dictionary = new \stdClass();
        foreach ($map as $key => $index) {
            $dictionary->{(string) $index} = (string) $key;
        }

        return ['data' => $data, 'dictionary' => $dictionary];
    }

    /**
     * @param array<mixed> $body
     */
    private static function json(int $status, array $body): RemoteResponse
    {
        return new RemoteResponse($status, (string) json_encode($body));
    }
}
