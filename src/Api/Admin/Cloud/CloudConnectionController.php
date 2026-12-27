<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Cloud;

use Closure;
use Quelora\Comments\Cloud\Availability\CloudAvailability;
use Quelora\Comments\Cloud\Availability\CloudClosed;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Connection\CloudConnectionStore;
use Quelora\Comments\Cloud\Connection\CloudDevOverrides;
use Quelora\Comments\Cloud\Connection\ConnectFailure;
use Quelora\Comments\Cloud\Connection\ConnectionTest;
use Quelora\Comments\Cloud\Connection\Connector;
use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Legal\CloudTerms;
use Quelora\Comments\Cloud\Legal\CloudTermsRequired;
use Quelora\Comments\Cloud\Sync\CloudSyncStatus;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The cloud connection's local routes (specs/cloud-mode.md §3.2 "Routes the Cloud tab adds", §4.4), all
 * `manage_options` and answered by WordPress in every mode:
 *
 * - `GET /cloud/status`: the mode, the `cid`, the saved connection (secrets as D46's mask and `hasValue`), the last
 *   call and test, the development overrides, `sync`, the cloud sync jobs' status (CloudSyncStatus: the pause,
 *   pending, retrying and failed jobs), `privacy` (`{"available"}`: whether the cloud reported the export and erasure
 *   of personal data, C6), `switchToCloud` (`{"allowed", "blockers", "warnings"}`: what a switch to cloud mode
 *   would meet, the migration's pre-flight of stage 5.7, CloudMigration::switchToCloud(), the privacy routes of
 *   decision D98 included) and `storage` (`{"outsideWebRoot", "webServer"}`: where export and import packages are
 *   kept and which web server WordPress detected, for the Cloud tab's advice, task 5.9) and `terms` (CloudTerms:
 *   the Terms of Service and Privacy Policy asked for, whether their acceptance is current, and the stored one with
 *   the accepting administrator's display name, `userName`, decision D149) and `availability`
 *   (`{"available", "signUpUrl", "checked"}`: whether Quelora Cloud takes new sites, decision D165). The status
 *   calls nothing remote: `availability` is the kept answer, and `{"available": false, "checked": false}` while
 *   nothing is kept, where the Cloud tab offers to ask. A connected site or one in cloud mode is never cut off by
 *   the switch and answers `{"available": true, "checked": false}`.
 * - `POST /cloud/availability`: an administrator asks whether Quelora Cloud takes new sites. The one remote read
 *   outside Connect: the switch (CloudAvailability), a request without site data, only for a site in local mode
 *   without a connection. Answers the status.
 * - `POST /cloud/terms` `{"termsVersion", "privacyVersion"}`: the current user, an administrator, accepts the
 *   versions the Cloud tab showed; 409 `terms_outdated` when they are not the ones this release asks for (a page
 *   loaded before an update). Answers the status. Calls nothing remote.
 * - `POST /cloud/connect` `{"connectionString": "...", "dashboardApiUrl": "..."}`: Connector. The answer's
 *   `cloudSettings` says whether the cloud client got the site's login and CORS values (`{"applied": true}`, or
 *   `false` with the failure's `code`). A saved connection lifts the pause of the sync jobs (a new key) and forgets
 *   the last connection test (the migration's pre-flight asks for a test of the connection in force).
 * - `POST /cloud/test`: ConnectionTest on the saved connection. A `whoami` step that passes lifts the pause too: the
 *   cloud accepts the key again.
 * - `DELETE /cloud/connect`: Disconnect, local mode only.
 *
 * Connect and Test connection send site data, so without the accepted terms they answer 409
 * `quelora_cloud_terms_required` and call nothing (D149). Connect without a saved connection answers 409
 * `quelora_cloud_closed` while the cloud takes no new site (D165).
 *
 * Errors are `{"success": false, "code": "<code>", "error": "<English text>"}`; the Cloud tab (stage 5.9) translates
 * by code. No response carries the connection string, the site key's secret or the widget secret.
 */
final class CloudConnectionController extends AdminController
{
    /** HTTP status and English text of each connect failure. */
    private const CONNECT_ERRORS = [
        ConnectFailure::INVALID_STRING => [400, 'The connection string is not valid.'],
        ConnectFailure::INVALID_DASHBOARD_URL => [400, 'The dashboard API URL is not valid.'],
        ConnectFailure::CID_MISMATCH => [
            409,
            'The connection string is for another client id, and this site already has comments or profiles.',
        ],
        ConnectFailure::CREDENTIALS_REFUSED => [502, 'Quelora Cloud refused the key in the connection string.'],
        ConnectFailure::CID_UNKNOWN => [
            502,
            'Quelora Cloud has no client with this client id, or the client has no widget secret.',
        ],
        ConnectFailure::CLOUD_CID_MISMATCH => [502, 'Quelora Cloud answered for another client id.'],
        ConnectFailure::DASHBOARD_URL_NEEDED => [
            422,
            'The URL in the connection string is not a Quelora Cloud dashboard API. Enter the dashboard API URL.',
        ],
        ConnectFailure::PUBLIC_API_UNKNOWN => [502, 'Quelora Cloud did not say where its public API is.'],
        ConnectFailure::WIDGET_SECRET_UNAVAILABLE => [
            502,
            'Quelora Cloud did not hand over the widget secret for this key.',
        ],
        ConnectFailure::UNAVAILABLE => [503, 'Quelora Cloud cannot be reached. Try again later.'],
        ConnectFailure::REFUSED => [502, 'Quelora Cloud refused the request.'],
        ConnectFailure::CRYPTO => [
            500,
            'The secrets cannot be encrypted on this server (OpenSSL or the encryption key).',
        ],
    ];

    /**
     * @param CloudConnectionStore $store     The saved connection.
     * @param CloudStatus          $status    The last call and test.
     * @param CloudMode            $mode      The site's mode.
     * @param CloudDevOverrides    $dev       Development overrides.
     * @param ClientId             $clientId  The site's `cid`.
     * @param Connector            $connector Connect.
     * @param ConnectionTest       $test      Test connection.
     * @param CloudSyncStatus      $sync      The sync jobs' status and pause.
     * @param Closure(): array{allowed: bool, blockers: list<string>, warnings: list<string>} $switchToCloud What a
     *                                       switch to cloud mode would meet.
     * @param CloudTerms           $terms     The acceptance of the cloud's terms.
     * @param Closure(): int       $userId    The current user.
     * @param Closure(int): ?string $userName A user's display name; null for a user that no longer exists.
     * @param (Closure(): array{outsideWebRoot: bool, webServer: string})|null $storage Where packages are kept; null
     *                                       where it is not under test.
     * @param CloudAvailability|null $availability Whether the cloud takes new sites (D165); null where it is not
     *                                       under test (always available).
     */
    public function __construct(
        private CloudConnectionStore $store,
        private CloudStatus $status,
        private CloudMode $mode,
        private CloudDevOverrides $dev,
        private ClientId $clientId,
        private Connector $connector,
        private ConnectionTest $test,
        private CloudSyncStatus $sync,
        private Closure $switchToCloud,
        private CloudTerms $terms,
        private Closure $userId,
        private Closure $userName,
        private ?Closure $storage = null,
        private ?CloudAvailability $availability = null
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                '/cloud/status',
                AdminCapability::CLOUD,
                fn (): WP_REST_Response => $this->json(['success' => true] + $this->describe()),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/cloud/availability',
                AdminCapability::CLOUD,
                fn (): WP_REST_Response => $this->checkAvailability(),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/cloud/terms',
                AdminCapability::CLOUD,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->acceptTerms($request),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/cloud/connect',
                AdminCapability::CLOUD,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->connect($request),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/cloud/test',
                AdminCapability::CLOUD,
                fn (): WP_REST_Response => $this->test(),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'DELETE',
                '/cloud/connect',
                AdminCapability::CLOUD,
                fn (): WP_REST_Response => $this->disconnect(),
                cloud: CloudPolicy::LOCAL
            ),
        ];
    }

    /**
     * Connect.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function connect(WP_REST_Request $request): WP_REST_Response
    {
        $body = Input::body($request);
        $string = $body['connectionString'] ?? null;
        $dashboard = $body['dashboardApiUrl'] ?? null;
        if (!is_string($string) || '' === trim($string) || (null !== $dashboard && !is_string($dashboard))) {
            return $this->failure(400, 'invalid_string', self::CONNECT_ERRORS[ConnectFailure::INVALID_STRING][1]);
        }
        try {
            $connected = $this->connector->connect($string, $dashboard);
        } catch (CloudClosed) {
            return $this->failure(409, CloudClosed::CODE, CloudClosed::MESSAGE);
        } catch (CloudTermsRequired) {
            return $this->termsRequired();
        } catch (ConnectFailure $failure) {
            [$status, $error] = self::CONNECT_ERRORS[$failure->reason];
            $extra = [];
            if (ConnectFailure::INVALID_STRING === $failure->reason) {
                $extra['part'] = $failure->detail;
            }
            if (ConnectFailure::DASHBOARD_URL_NEEDED === $failure->reason) {
                $extra['publicApiUrl'] = $failure->detail;
            }
            $response = $this->failure($status, $failure->reason, $error, $extra);
            $retry = $failure->cloud?->retryAfter;
            if (CloudFailure::UNAVAILABLE === $failure->cloud?->kind && null !== $retry) {
                $response->header('Retry-After', (string) $retry);
            }

            return $response;
        }
        $this->sync->resume();
        $this->status->forgetTest();

        return $this->json([
            'success' => true,
            'cidAdopted' => $connected['cidAdopted'],
            'cloudSettings' => $connected['cloudSettings'],
        ] + $this->describe());
    }

    /**
     * Test connection.
     */
    private function test(): WP_REST_Response
    {
        $connection = $this->store->load($this->clientId->current());
        if (null === $connection) {
            return $this->failure(409, 'not_connected', 'The site is not connected to Quelora Cloud.');
        }

        try {
            $result = $this->test->run($connection);
        } catch (CloudTermsRequired) {
            return $this->termsRequired();
        }
        $whoami = $result['steps'][0] ?? null;
        if (null !== $whoami && 'whoami' === $whoami['id'] && ConnectionTest::PASS === $whoami['status']) {
            $this->sync->resume();
        }

        return $this->json($result);
    }

    /**
     * Accept the cloud's Terms of Service and Privacy Policy, in the versions the Cloud tab showed.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function acceptTerms(WP_REST_Request $request): WP_REST_Response
    {
        $body = Input::body($request);
        if (
            !is_string($body['termsVersion'] ?? null) || !is_string($body['privacyVersion'] ?? null)
        ) {
            return $this->failure(400, 'invalid_terms', 'termsVersion and privacyVersion are required.');
        }
        $required = $this->terms->required();
        if (
            $body['termsVersion'] !== $required['termsVersion']
            || $body['privacyVersion'] !== $required['privacyVersion']
        ) {
            return $this->failure(
                409,
                'terms_outdated',
                'The Terms of Service or the Privacy Policy changed since this page was loaded. Reload it.'
            );
        }
        $this->terms->accept(($this->userId)());

        return $this->json(['success' => true] + $this->describe());
    }

    /**
     * The answer of an action that needs the accepted terms.
     */
    private function termsRequired(): WP_REST_Response
    {
        return $this->failure(409, CloudTermsRequired::CODE, CloudTermsRequired::MESSAGE);
    }

    /**
     * The terms as the Cloud tab shows them: with the name of the administrator who accepted.
     *
     * @return array<string, mixed>
     */
    private function describeTerms(): array
    {
        $terms = $this->terms->describe();
        if (null !== $terms['accepted']) {
            $terms['accepted']['userName'] = ($this->userName)($terms['accepted']['userId']);
        }

        return $terms;
    }

    /**
     * Disconnect: local mode only, so the widget and the admin never point at a cloud the site can no longer reach.
     */
    private function disconnect(): WP_REST_Response
    {
        if (!$this->mode->isLocal()) {
            return $this->failure(409, 'not_local', 'Switch the site back to local mode before disconnecting.');
        }
        $this->store->clear();
        $this->status->clear();

        return $this->json(['success' => true] + $this->describe());
    }

    /**
     * The connection as the Cloud tab shows it; secrets as D46's mask and `hasValue`.
     *
     * @return array<string, mixed>
     */
    private function describe(): array
    {
        $cid = $this->clientId->current();
        $connection = $this->store->load($cid);
        $described = null;
        if (null !== $connection) {
            $key = $connection->siteKey;
            $described = [
                'dashboardApiUrl' => $connection->dashboardApiUrl,
                'publicApiUrl' => $connection->publicApiUrl,
                'siteKey' => [
                    'keyId' => $key?->keyId,
                    'value' => null === $key ? '' : $key->secret->masked(),
                    'hasValue' => null !== $key,
                ],
                'widgetSecret' => [
                    'value' => $connection->widgetSecret->masked(),
                    'hasValue' => $connection->widgetSecret->hasValue(),
                ],
                'unreadable' => $this->store->unreadable(),
            ];
        }

        return [
            'mode' => $this->mode->current(),
            'cid' => $cid,
            'connected' => null !== $connection,
            'connection' => $described,
            'status' => (object) $this->status->read(),
            'development' => $this->dev->describe(),
            'sync' => $this->sync->describe(),
            'privacy' => ['available' => $this->status->offersPrivacy()],
            'switchToCloud' => ($this->switchToCloud)(),
            'storage' => null === $this->storage ? null : ($this->storage)(),
            'terms' => $this->describeTerms(),
            'availability' => $this->describeAvailability(null !== $connection),
        ];
    }

    /**
     * Whether the cloud takes new sites, as last answered to a site in local mode without a connection (D165). Never
     * asks: `checked` false with `available` false means nothing is kept.
     *
     * @return array{available: bool, signUpUrl: string|null, checked: bool}
     */
    private function describeAvailability(bool $connected): array
    {
        if (null === $this->availability || $connected || !$this->mode->isLocal()) {
            return ['available' => true, 'signUpUrl' => null, 'checked' => false];
        }
        $answer = $this->availability->known();
        if (null === $answer) {
            return ['available' => false, 'signUpUrl' => null, 'checked' => false];
        }

        return ['available' => $answer['available'], 'signUpUrl' => $answer['signUpUrl'], 'checked' => true];
    }

    /**
     * An administrator asks whether Quelora Cloud takes new sites: reads the switch, for a site it applies to.
     */
    private function checkAvailability(): WP_REST_Response
    {
        if (
            null !== $this->availability
            && $this->mode->isLocal()
            && null === $this->store->load($this->clientId->current())
        ) {
            $this->availability->refresh();
        }

        return $this->json(['success' => true] + $this->describe());
    }

    /**
     * An error answer.
     *
     * @param array<string, mixed> $extra More members.
     */
    private function failure(int $status, string $code, string $error, array $extra = []): WP_REST_Response
    {
        return new WP_REST_Response(['success' => false, 'code' => $code, 'error' => $error] + $extra, $status);
    }
}
