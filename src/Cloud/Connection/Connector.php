<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Connection;

use Closure;
use Quelora\Comments\Cloud\Admin\CloudLoginSetup;
use Quelora\Comments\Cloud\Availability\CloudAvailability;
use Quelora\Comments\Cloud\Availability\CloudClosed;
use Quelora\Comments\Cloud\Http\CloudClient;
use Quelora\Comments\Cloud\Http\CloudClients;
use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Legal\CloudTerms;
use Quelora\Comments\Cloud\Legal\CloudTermsRequired;
use Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable;
use Quelora\Comments\Infrastructure\Crypto\InvalidEncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Settings\ClientId;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are codes, never output.

/**
 * Connect (specs/cloud-mode.md §4.4): parses the connection string, fetches the integration config and, with a site
 * key, the widget secret, and saves the connection only when both succeeded, so a typo never leaves a half-made
 * connection behind.
 *
 * Once saved, the cloud client gets the site's external-session login values and CORS origin (§3.4 item 4,
 * CloudLoginSetup). A failure there does not undo the connection: the answer says so, and the mode switch sets them
 * again before the widget uses the cloud. A connection without a site key (an older string) skips the step.
 *
 * The `cid` of the string must be the site's (decision D99). A site without community data yet (no comment, no
 * profile) adopts the string's `cid` instead, the one case where `quelora_client_id` changes.
 *
 * With the older `URL:CID:SECRET` string, the URL is tried as the dashboard API first; when it is not one (the cloud
 * dashboard prints the public API URL there), the administrator gives the dashboard API URL in the advanced field
 * and the string's URL becomes the public API URL. Otherwise the public API URL is the one the integration config
 * names (C3's `publicApiUrl`, today's `apiUrl`).
 */
final class Connector
{
    /** What the reference dashboard API answers for a `cid` it does not know (integrationAuthMiddleware.js:38). */
    private const NO_CLIENT_SECRET = 'no Integration Secret';

    /** @var Closure(): bool */
    private Closure $hasCommunityData;

    /**
     * @param CloudConnectionStore $store            The saved connection.
     * @param CloudClients         $clients          Builds the client of the connection being made.
     * @param CloudStatus          $status           Receives the cloud's capabilities.
     * @param CloudDevOverrides    $dev              Development overrides.
     * @param ClientId             $clientId         The site's `cid`.
     * @param Closure(): bool      $hasCommunityData Whether the site has a comment or a profile.
     * @param CloudTerms           $terms            The acceptance of the cloud's terms (D149).
     * @param CloudLoginSetup|null $login            Sets the cloud client's login and CORS values; null for none.
     * @param CloudAvailability|null $availability   Whether the cloud takes new sites (D165); null where it is not
     *                                               under test.
     */
    public function __construct(
        private CloudConnectionStore $store,
        private CloudClients $clients,
        private CloudStatus $status,
        private CloudDevOverrides $dev,
        private ClientId $clientId,
        Closure $hasCommunityData,
        private CloudTerms $terms,
        private ?CloudLoginSetup $login = null,
        private ?CloudAvailability $availability = null
    ) {
        $this->hasCommunityData = $hasCommunityData;
    }

    /**
     * Connects and saves the connection.
     *
     * @param string      $connectionString What the administrator pasted.
     * @param string|null $dashboardApiUrl  The advanced dashboard API URL, for an older string; null or `""` for none.
     * @return array{cid: string, cidAdopted: bool, siteKey: bool, dashboardApiUrl: string, publicApiUrl: string,
     *               cloudSettings: array{applied: bool, code?: string}}
     * @throws CloudClosed   When the cloud takes no new site and the site has no connection yet (D165): a
     *                            connected site may connect again (a new key); nothing was sent or saved.
     * @throws CloudTermsRequired Without the accepted terms; nothing was sent or saved.
     * @throws ConnectFailure     When nothing was saved.
     */
    public function connect(string $connectionString, ?string $dashboardApiUrl): array
    {
        // The terms first: the availability switch is read from Quelora's server, and nothing is contacted before
        // an administrator accepted them (WordPress.org guideline 7).
        $this->terms->require();
        if (null !== $this->availability && null === $this->store->load($this->clientId->current())) {
            $this->availability->require();
        }
        try {
            $parsed = ConnectionString::parse($connectionString, $this->dev->honoured());
        } catch (InvalidConnectionString $invalid) {
            throw new ConnectFailure(ConnectFailure::INVALID_STRING, $invalid->reason);
        }
        $adopt = $parsed->cid !== $this->clientId->current();
        if ($adopt && ($this->hasCommunityData)()) {
            throw new ConnectFailure(ConnectFailure::CID_MISMATCH);
        }
        $explicit = null;
        if (null !== $dashboardApiUrl && '' !== trim($dashboardApiUrl)) {
            $explicit = ConnectionString::baseUrl(trim($dashboardApiUrl), $this->dev->honoured());
            if (null === $explicit) {
                throw new ConnectFailure(ConnectFailure::INVALID_DASHBOARD_URL);
            }
        }
        $dashboard = $explicit ?? $parsed->url;
        $client = $this->clients->of(new CloudConnection(
            $parsed->cid,
            $this->dev->dashboardApiUrl() ?? $dashboard,
            '',
            $parsed->siteKey,
            $parsed->widgetSecret
        ));

        $urlFromString = null === $explicit && null === $this->dev->dashboardApiUrl();
        $config = $this->integrationConfig($client, $parsed, $urlFromString);
        // An older string's URL is the public API's when the administrator named the dashboard API apart (§4.3).
        $stringIsPublic = ConnectionString::LEGACY === $parsed->version && null !== $explicit
            && $explicit !== $parsed->url;
        $public = ($stringIsPublic ? $parsed->url : null) ?? self::publicApiUrl($config, $this->dev->honoured());
        if (null === $public && null === $this->dev->publicApiUrl()) {
            throw new ConnectFailure(ConnectFailure::PUBLIC_API_UNKNOWN);
        }
        $secret = null === $parsed->siteKey ? $parsed->widgetSecret : $this->widgetSecret($client);

        try {
            $this->store->save(new CloudConnection($parsed->cid, $dashboard, $public ?? '', $parsed->siteKey, $secret));
        } catch (CryptoUnavailable | InvalidEncryptionKey) {
            throw new ConnectFailure(ConnectFailure::CRYPTO);
        }
        $capabilities = $config['capabilities'] ?? null;
        $apiVersion = $config['apiVersion'] ?? null;
        // The key may be another tenant's: its status is learned again (whoami, or a refusal of the login setup).
        $this->status->forgetTenant();
        $this->status->recordIntegration(
            is_array($capabilities) ? $capabilities : [],
            is_string($apiVersion) ? $apiVersion : null,
            ConnectionString::dashboardUrl($config, $this->dev->honoured())
        );
        if ($adopt) {
            $this->clientId->adopt($parsed->cid);
        }

        return [
            'cid' => $parsed->cid,
            'cidAdopted' => $adopt,
            'siteKey' => null !== $parsed->siteKey,
            'dashboardApiUrl' => $dashboard,
            'publicApiUrl' => $public ?? '',
            'cloudSettings' => $this->applyLogin($parsed->cid),
        ];
    }

    /**
     * Sets the cloud client's login and CORS values over the connection just saved (§3.4 item 4).
     *
     * @return array{applied: bool, code?: string} `code` is the status code of the failure (`site_key_missing`,
     *                                             `http_403`, `timeout`, …).
     */
    private function applyLogin(string $cid): array
    {
        $connection = null === $this->login ? null : $this->store->load($cid);
        if (null === $this->login || null === $connection) {
            return ['applied' => false, 'code' => 'not_run'];
        }
        try {
            $this->login->apply($this->clients->of($connection));
        } catch (CloudFailure $failure) {
            return ['applied' => false, 'code' => $failure->errorCode];
        }

        return ['applied' => true];
    }

    /**
     * The integration config (cloud item C3): today's route, `POST /client/{cid}/v1/integration/config`.
     *
     * @param bool $urlFromString Whether the dashboard API URL is the string's own URL (no advanced field).
     * @return array<mixed>
     * @throws ConnectFailure
     */
    private function integrationConfig(CloudClient $client, ConnectionString $parsed, bool $urlFromString): array
    {
        try {
            $config = $client->dashboard(
                'POST',
                '/client/' . rawurlencode($parsed->cid) . '/v1/integration/config',
                [],
                [],
                CloudClient::AUTH_INTEGRATION,
                CloudClient::READ_TIMEOUT
            )->body;
        } catch (CloudFailure $failure) {
            throw self::configFailure($failure, $parsed, $urlFromString);
        }
        $cid = is_array($config['config'] ?? null) ? ($config['config']['cid'] ?? null) : null;
        $cid = $config['cid'] ?? $cid;
        if (is_string($cid) && strtoupper($cid) !== $parsed->cid) {
            throw new ConnectFailure(ConnectFailure::CLOUD_CID_MISMATCH);
        }

        return $config;
    }

    /**
     * The widget secret, fetched with the site key (cloud item C1, `POST /client/{cid}/v1/integration/secret`).
     *
     * @throws ConnectFailure
     */
    private function widgetSecret(CloudClient $client): Secret
    {
        try {
            $body = $client->dashboard(
                'POST',
                '/client/' . rawurlencode($client->connection()->cid) . '/v1/integration/secret',
                [],
                [],
                CloudClient::AUTH_SITE_KEY,
                CloudClient::READ_TIMEOUT
            )->body;
        } catch (CloudFailure $failure) {
            throw new ConnectFailure(ConnectFailure::WIDGET_SECRET_UNAVAILABLE, '', $failure);
        }
        $secret = $body['jwtSecret'] ?? null;
        if (!is_string($secret) || '' === $secret) {
            throw new ConnectFailure(ConnectFailure::WIDGET_SECRET_UNAVAILABLE);
        }

        return Secret::of($secret);
    }

    /**
     * The public API URL the integration config names: C3's `publicApiUrl`, otherwise today's `apiUrl` (top level or
     * in `config`).
     *
     * @param array<mixed> $config
     */
    private static function publicApiUrl(array $config, bool $allowHttp): ?string
    {
        $inner = is_array($config['config'] ?? null) ? $config['config'] : [];
        foreach ([$config['publicApiUrl'] ?? null, $config['apiUrl'] ?? null, $inner['apiUrl'] ?? null] as $url) {
            $url = is_string($url) ? ConnectionString::baseUrl($url, $allowHttp) : null;
            if (null !== $url) {
                return $url;
            }
        }

        return null;
    }

    /**
     * The connect failure behind a failed integration config call.
     */
    private static function configFailure(
        CloudFailure $failure,
        ConnectionString $parsed,
        bool $urlFromString
    ): ConnectFailure {
        if (CloudFailure::UNAVAILABLE === $failure->kind) {
            return new ConnectFailure(ConnectFailure::UNAVAILABLE, '', $failure);
        }
        if (403 === $failure->status && str_contains($failure->cloudMessage, self::NO_CLIENT_SECRET)) {
            return new ConnectFailure(ConnectFailure::CID_UNKNOWN, '', $failure);
        }
        if (CloudFailure::AUTH === $failure->kind || 403 === $failure->status) {
            return new ConnectFailure(ConnectFailure::CREDENTIALS_REFUSED, '', $failure);
        }
        if (404 === $failure->status && ConnectionString::LEGACY === $parsed->version && $urlFromString) {
            // Not a dashboard API route: the older string's URL is the public API's.
            return new ConnectFailure(ConnectFailure::DASHBOARD_URL_NEEDED, $parsed->url, $failure);
        }
        if (404 === $failure->status) {
            return new ConnectFailure(ConnectFailure::CID_UNKNOWN, '', $failure);
        }

        return new ConnectFailure(ConnectFailure::REFUSED, '', $failure);
    }
}
