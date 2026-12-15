<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Connection;

use Closure;
use Quelora\Comments\Cloud\Http\CloudClient;
use Quelora\Comments\Cloud\Http\CloudClients;
use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Legal\CloudTerms;
use Quelora\Comments\Cloud\Legal\CloudTermsRequired;
use Quelora\Comments\Cloud\SiteVerification\SiteClaimRelay;

/**
 * Test connection (specs/cloud-mode.md §4.4): four steps, each `pass`, `fail` or `skip` with a code the Cloud tab
 * turns into a message and a fix.
 *
 * 1. `whoami`: the site key and the `cid` (cloud item C4). Skipped without a site key (a connection made with the
 *    older string). Its `tenant.status` (`active`, `suspended` or `read_only`, bridge contract v1) is recorded
 *    (CloudStatus, decisions D150 and D154); a suspended or read-only tenant does not fail the step: the key is fine.
 *    It is the one answer that takes a tenant out of `read_only`.
 * 2. `config`: the integration config (C3) answers for this `cid`; signed with the site key, or with the widget
 *    secret when there is no key. Its `capabilities` replace the ones recorded at connect (the privacy routes of
 *    decision D98 may have appeared since).
 * 3. `cors`: an anonymous GET of the public API's `/health` with `Origin` = the site's origin and `X-Client-Id`, as
 *    the widget sends it, must come back with `Access-Control-Allow-Origin` for that origin. A preflight would prove
 *    nothing: the cloud answers every preflight (`ref/quelora-common/config/dynamicCorsConfig.js:77-78`) and refuses
 *    the actual request.
 * 4. `token`: the widget secret signs tokens the cloud accepts: whoami verifies a test token (C4 `widgetToken`);
 *    without whoami, a `config` call signed with the widget secret proves the same (the cloud verifies it with the
 *    client's `login.jwtSecret`).
 *
 * `success` means no step failed; `complete` means every step passed.
 *
 * After a whoami step that passed, the test also reads the site claim the portal left with the cloud (SiteClaimRelay,
 * decision D156), unless whoami said none is pending (`tenant.siteClaimPending: false`). It is not a step: its
 * outcome only changes the token the site serves, never the test's result.
 *
 * The steps send the site's address and origin, so the test needs the cloud's current Terms of Service and Privacy
 * Policy accepted by an administrator (CloudTerms, decision D149): without them it throws CloudTermsRequired before
 * any call.
 */
final class ConnectionTest
{
    public const PASS = 'pass';

    public const FAIL = 'fail';

    public const SKIP = 'skip';

    /** @var Closure(): string */
    private Closure $siteOrigin;

    /** @var Closure(): int */
    private Closure $clock;

    /**
     * @param CloudClients      $clients    Builds the client of the saved connection.
     * @param CloudStatus       $status     Records the outcome.
     * @param Closure(): string $siteOrigin Returns the origin of the site's home URL (`https://example.com`).
     * @param Closure(): int    $clock      Returns the current Unix time.
     * @param CloudTerms        $terms      The acceptance of the cloud's terms (D149).
     * @param SiteClaimRelay|null $relay    Reads the site claim (D156); null where it is not under test.
     */
    public function __construct(
        private CloudClients $clients,
        private CloudStatus $status,
        Closure $siteOrigin,
        Closure $clock,
        private CloudTerms $terms,
        private ?SiteClaimRelay $relay = null
    ) {
        $this->siteOrigin = $siteOrigin;
        $this->clock = $clock;
    }

    /**
     * Runs the steps against a saved connection and records the outcome.
     *
     * @return array{success: bool, complete: bool, steps: list<array{id: string, status: string, code: string}>}
     * @throws CloudTermsRequired Without the accepted terms; nothing was sent.
     */
    public function run(CloudConnection $connection): array
    {
        $this->terms->require();
        $client = $this->clients->of($connection);
        $cidPath = '/client/' . rawurlencode($connection->cid) . '/v1/integration';

        [$whoami, $whoamiBody] = $this->whoami($client, $cidPath);
        $this->siteClaim($client, $cidPath, $whoami, $whoamiBody);
        $config = $this->config($client, $cidPath);
        $steps = [$whoami, $config, $this->cors($client), $this->token($client, $whoami, $whoamiBody, $config)];

        $failed = array_filter($steps, static fn (array $step): bool => self::FAIL === $step['status']);
        $passed = array_filter($steps, static fn (array $step): bool => self::PASS === $step['status']);
        $result = ['success' => [] === $failed, 'complete' => count($passed) === count($steps), 'steps' => $steps];
        $this->status->recordTest($result, ($this->clock)());

        return $result;
    }

    /**
     * Step 1.
     *
     * @return array{0: array{id: string, status: string, code: string}, 1: array<mixed>}
     */
    private function whoami(CloudClient $client, string $cidPath): array
    {
        if (!$client->canSignAsSite()) {
            return [self::step('whoami', self::SKIP, 'no_site_key'), []];
        }
        $connection = $client->connection();
        $body = $connection->widgetSecret->hasValue()
            ? ['widgetToken' => $this->clients->signer()->testWidgetToken($connection->widgetSecret, $connection->cid)]
            : [];
        try {
            $answer = $client->dashboard(
                'POST',
                $cidPath . '/whoami',
                $body,
                [],
                CloudClient::AUTH_SITE_KEY,
                CloudClient::READ_TIMEOUT
            )->body;
        } catch (CloudFailure $failure) {
            // A cloud with C1 names key problems with `site_key_*` codes (AUTH); any other refusal means the route
            // is missing, as on a cloud without C4, where `/v1/*` answers 403 to anything but the raw secret.
            $code = CloudFailure::AUTH === $failure->kind ? 'credentials_refused' : 'whoami_unavailable';

            return [
                self::step('whoami', self::FAIL, CloudFailure::UNAVAILABLE === $failure->kind ? 'unavailable' : $code),
                [],
            ];
        }
        if (!is_string($answer['cid'] ?? null) || strtoupper($answer['cid']) !== $connection->cid) {
            return [self::step('whoami', self::FAIL, 'cid_mismatch'), []];
        }
        // Bridge contract v1 §7 items 7 and 18: whoami stays open to a suspended or read-only tenant and says so
        // (decisions D150 and D154).
        $tenant = is_array($answer['tenant'] ?? null) ? $answer['tenant'] : [];
        if (is_string($tenant['status'] ?? null)) {
            $this->status->recordTenant($tenant['status'], ($this->clock)());
        }

        return [self::step('whoami', self::PASS, 'ok'), $answer];
    }

    /**
     * Reads the site claim after a whoami step that passed (D156); whoami's `tenant.siteClaimPending: false` spares
     * the call. A cloud without the flag is asked too.
     *
     * @param array{id: string, status: string, code: string} $whoami     Step 1.
     * @param array<mixed>                                    $whoamiBody Step 1's answer.
     */
    private function siteClaim(CloudClient $client, string $cidPath, array $whoami, array $whoamiBody): void
    {
        if (null === $this->relay || self::PASS !== $whoami['status']) {
            return;
        }
        $tenant = is_array($whoamiBody['tenant'] ?? null) ? $whoamiBody['tenant'] : [];
        if (false === ($tenant['siteClaimPending'] ?? null)) {
            $this->relay->notPending();

            return;
        }
        $this->relay->refresh($client, $cidPath);
    }

    /**
     * Step 2.
     *
     * @return array{id: string, status: string, code: string}
     */
    private function config(CloudClient $client, string $cidPath): array
    {
        try {
            $answer = $client->dashboard(
                'POST',
                $cidPath . '/config',
                [],
                [],
                CloudClient::AUTH_INTEGRATION,
                CloudClient::READ_TIMEOUT
            )->body;
        } catch (CloudFailure $failure) {
            return self::failed('config', $failure);
        }
        $cid = $answer['cid'] ?? (is_array($answer['config'] ?? null) ? ($answer['config']['cid'] ?? null) : null);
        if (is_string($cid) && strtoupper($cid) !== $client->connection()->cid) {
            return self::step('config', self::FAIL, 'cid_mismatch');
        }
        // What the cloud offers may have changed since the site connected (C12: privacy, D98).
        $capabilities = $answer['capabilities'] ?? null;
        $apiVersion = $answer['apiVersion'] ?? null;
        $this->status->recordIntegration(
            is_array($capabilities) ? $capabilities : [],
            is_string($apiVersion) ? $apiVersion : null,
            // `http` only where the site already calls the cloud over `http` (the development overrides allowed it).
            ConnectionString::dashboardUrl($answer, str_starts_with($client->connection()->dashboardApiUrl, 'http:'))
        );

        return self::step('config', self::PASS, 'ok');
    }

    /**
     * Step 3.
     *
     * @return array{id: string, status: string, code: string}
     */
    private function cors(CloudClient $client): array
    {
        $origin = ($this->siteOrigin)();
        try {
            $response = $client->publicGet('/health', ['Origin' => $origin]);
        } catch (CloudFailure $failure) {
            $code = 'public_api_unknown' === $failure->errorCode ? $failure->errorCode : 'unavailable';

            return self::step('cors', self::FAIL, $code);
        }
        $allowed = $response->header('Access-Control-Allow-Origin');
        if (null !== $allowed && (strtolower(trim($allowed)) === strtolower($origin) || '*' === trim($allowed))) {
            return self::step('cors', self::PASS, 'ok');
        }
        if ($response->status >= 400 && $response->status < 500) {
            // The public API refused the request itself (an unknown `cid`), not the origin.
            return self::step('cors', self::FAIL, 'cid_refused');
        }

        return self::step('cors', self::FAIL, 'origin_refused');
    }

    /**
     * Step 4.
     *
     * @param array{id: string, status: string, code: string} $whoami     Step 1.
     * @param array<mixed>                                    $whoamiBody Step 1's answer.
     * @param array{id: string, status: string, code: string} $config     Step 2.
     * @return array{id: string, status: string, code: string}
     */
    private function token(CloudClient $client, array $whoami, array $whoamiBody, array $config): array
    {
        $connection = $client->connection();
        if (!$connection->widgetSecret->hasValue()) {
            return self::step('token', self::FAIL, 'no_widget_secret');
        }
        if (self::PASS === $whoami['status']) {
            $verdict = is_array($whoamiBody['widgetToken'] ?? null) ? $whoamiBody['widgetToken'] : [];
            if (!array_key_exists('valid', $verdict)) {
                return self::step('token', self::SKIP, 'needs_whoami');
            }

            return true === $verdict['valid']
                ? self::step('token', self::PASS, 'ok')
                : self::step('token', self::FAIL, 'widget_secret_refused');
        }
        if (null === $connection->siteKey && self::PASS === $config['status']) {
            return self::step('token', self::PASS, 'verified_by_config');
        }

        return self::step('token', self::SKIP, 'needs_whoami');
    }

    /**
     * A failed step from a cloud failure of the integration config.
     *
     * @return array{id: string, status: string, code: string}
     */
    private static function failed(string $id, CloudFailure $failure): array
    {
        $code = match (true) {
            CloudFailure::UNAVAILABLE === $failure->kind => 'unavailable',
            // The reference answer for a `cid` it does not know (integrationAuthMiddleware.js:38).
            403 === $failure->status && str_contains($failure->cloudMessage, 'no Integration Secret') => 'cid_unknown',
            CloudFailure::AUTH === $failure->kind, 403 === $failure->status => 'credentials_refused',
            404 === $failure->status => 'cid_unknown',
            default => 'refused',
        };

        return self::step($id, self::FAIL, $code);
    }

    /**
     * @return array{id: string, status: string, code: string}
     */
    private static function step(string $id, string $status, string $code): array
    {
        return ['id' => $id, 'status' => $status, 'code' => $code];
    }
}
