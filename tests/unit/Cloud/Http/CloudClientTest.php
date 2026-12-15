<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Http;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Connection\CloudConnection;
use Quelora\Comments\Cloud\Connection\SiteKey;
use Quelora\Comments\Cloud\Http\CloudClient;
use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Cloud\Http\CloudSigner;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Http\TransportCipher;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteResponse;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * CloudClient (specs/cloud-mode.md §3.1 items 3, 5, 6, 7, 9): credentials and headers, timeouts and retries, error
 * classification, plain JSON, and the status record.
 */
final class CloudClientTest extends TestCase
{
    private const NOW = 1800000000;

    private InMemoryOptionStore $options;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
    }

    public function testARequestIsSignedWithTheSiteKeyAndNamesTheCid(): void
    {
        $cloud = (new MockCloud(self::NOW))->complete();

        $path = '/client/' . MockCloud::CID . '/v1/integration/whoami';

        $answer = $this->client($cloud)->dashboard('POST', $path, []);

        self::assertSame(MockCloud::CID, $answer->body['cid']);
        $request = $cloud->requests[0];
        self::assertSame(MockCloud::CID, $request['headers']['X-Client-Id']);
        self::assertSame('{}', $request['body']);
        self::assertSame('application/json', $request['headers']['Content-Type']);
        self::assertTrue($request['publicOnly']);
        self::assertStringNotContainsString(MockCloud::KEY_SECRET, (string) json_encode($request));
    }

    public function testReadsWaitTenSecondsAndWritesTwenty(): void
    {
        $http = RecordedRemoteHttp::body('{}');
        $client = $this->client($http);

        $client->dashboard('GET', '/stats/get');
        $client->dashboard('PUT', '/client/update-cid', ['a' => 1]);
        $client->dashboard('POST', '/x', [], [], CloudClient::AUTH_SITE_KEY, CloudClient::READ_TIMEOUT);

        self::assertSame([10.0, 20.0, 10.0], array_column($http->requests, 'timeout'));
    }

    public function testTheQueryIsEncoded(): void
    {
        $http = RecordedRemoteHttp::body('{}');

        $this->client($http)->dashboard('GET', '/client/posts', null, ['cid' => MockCloud::CID, 'q' => 'a b&c']);

        self::assertSame(
            MockCloud::DASHBOARD . '/client/posts?cid=' . MockCloud::CID . '&q=a%20b%26c',
            $http->requests[0]['url']
        );
    }

    public function testAGetIsRetriedOnceWhenNoAnswerArrived(): void
    {
        $http = RecordedRemoteHttp::answers('cURL error 28: Operation timed out', new RemoteResponse(200, '{"a":1}'));

        self::assertSame(['a' => 1], $this->client($http)->dashboard('GET', '/stats/get')->body);
        self::assertCount(2, $http->requests);
    }

    public function testAGetIsNotRetriedTwice(): void
    {
        $http = RecordedRemoteHttp::failing('cURL error 28: Operation timed out');

        $failure = $this->failure(fn () => $this->client($http)->dashboard('GET', '/stats/get'));

        self::assertSame(CloudFailure::UNAVAILABLE, $failure->kind);
        self::assertSame('timeout', $failure->errorCode);
        self::assertCount(2, $http->requests);
    }

    public function testOtherMethodsAreNeverRetried(): void
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $http = RecordedRemoteHttp::answers('cURL error 7: Failed to connect', new RemoteResponse(200, '{}'));

            $failure = $this->failure(fn () => $this->client($http)->dashboard($method, '/client/trash', []));

            self::assertSame('network', $failure->errorCode, $method);
            self::assertCount(1, $http->requests, $method . ' is sent once: no duplicate writes.');
        }
    }

    /**
     * @return array<string, array{RemoteResponse|string, string, string}>
     */
    public static function failures(): array
    {
        return [
            'status 401' => [new RemoteResponse(401, '{"success":false}'), CloudFailure::AUTH, 'http_401'],
            '403 site key' => [
                new RemoteResponse(403, '{"success":false,"code":"site_key_revoked","message":"Revoked"}'),
                CloudFailure::AUTH,
                'http_403',
            ],
            '403 tenant suspended' => [
                new RemoteResponse(403, '{"success":false,"code":"tenant_suspended","message":"Suspended"}'),
                CloudFailure::SUSPENDED,
                'http_403',
            ],
            '403 tenant read-only' => [
                new RemoteResponse(403, '{"success":false,"code":"tenant_read_only","message":"No plan"}'),
                CloudFailure::READ_ONLY,
                'http_403',
            ],
            '403 other' => [
                new RemoteResponse(403, '{"success":false,"error":"Access denied"}'),
                CloudFailure::REFUSED,
                'http_403',
            ],
            '404 html' => [new RemoteResponse(404, '<pre>Cannot GET</pre>'), CloudFailure::REFUSED, 'http_404'],
            'status 429' => [new RemoteResponse(429, '{"success":false}'), CloudFailure::UNAVAILABLE, 'http_429'],
            'status 500' => [new RemoteResponse(500, '{"error":"boom"}'), CloudFailure::UNAVAILABLE, 'http_500'],
            'status 302' => [new RemoteResponse(302, ''), CloudFailure::UNAVAILABLE, 'http_302'],
            '200 not json' => [new RemoteResponse(200, '<html>'), CloudFailure::UNAVAILABLE, 'invalid_response'],
            'dns' => ['cURL error 6: Could not resolve host: cloud', CloudFailure::UNAVAILABLE, 'dns'],
            'tls' => ['cURL error 60: SSL certificate problem', CloudFailure::UNAVAILABLE, 'tls'],
            'refused url' => ['A valid URL was not provided.', CloudFailure::UNAVAILABLE, 'url_refused'],
        ];
    }

    /**
     * @dataProvider failures
     */
    public function testFailuresAreClassified(RemoteResponse|string $answer, string $kind, string $code): void
    {
        $client = $this->client(RecordedRemoteHttp::answers($answer));

        $failure = $this->failure(fn () => $client->dashboard('POST', '/x', []));

        self::assertSame($kind, $failure->kind);
        self::assertSame($code, $failure->errorCode);
    }

    public function testARefusalKeepsTheCloudMessageAndARateLimitItsRetryAfter(): void
    {
        $refused = $this->failure(fn () => $this->client(RecordedRemoteHttp::answers(
            new RemoteResponse(400, '{"success":false,"message":"Payload must contain an items array"}')
        ))->dashboard('POST', '/x', []));
        $limited = $this->failure(fn () => $this->client(RecordedRemoteHttp::answers(
            new RemoteResponse(429, '{"success":false,"error":"Too many requests"}', ['Retry-After' => '30'])
        ))->dashboard('POST', '/x', []));

        self::assertSame('Payload must contain an items array', $refused->cloudMessage);
        self::assertSame(400, $refused->status);
        self::assertSame(30, $limited->retryAfter);
    }

    public function testACompressedBodyComesBackPlainAndTheTransportWrapperOpens(): void
    {
        $cloud = (new MockCloud(self::NOW))->complete();

        $body = $this->client($cloud)->dashboard('GET', '/user/clients')->body;

        self::assertSame(MockCloud::CID, $body['clients'][0]['cid']);
        self::assertSame(
            $cloud->admin->config,
            TransportCipher::unwrap($body['clients'][0]['config'], MockCloud::CID)
        );
    }

    public function testWithoutASiteKeyOnlyIntegrationRoutesAreSigned(): void
    {
        $http = RecordedRemoteHttp::body('{}');
        $client = $this->client($http, false);

        $client->dashboard('POST', '/client/x/v1/integration/config', [], [], CloudClient::AUTH_INTEGRATION);
        $failure = $this->failure(fn () => $client->dashboard('GET', '/stats/get'));

        self::assertFalse($client->canSignAsSite());
        self::assertSame(CloudFailure::AUTH, $failure->kind);
        self::assertSame('site_key_missing', $failure->errorCode);
        self::assertCount(1, $http->requests, 'Nothing is sent without a credential.');
    }

    public function testTheDevelopmentStopgapSignsSiteRoutesWithTheWidgetSecret(): void
    {
        $http = RecordedRemoteHttp::body('{}');
        $client = $this->client($http, false, true);

        $client->dashboard('GET', '/stats/get');

        self::assertTrue($client->canSignAsSite());
        self::assertStringStartsWith('Bearer ', $http->requests[0]['headers']['Authorization']);
    }

    public function testEachCallIsRecordedWithoutBodyHeaderOrSecret(): void
    {
        $cloud = (new MockCloud(self::NOW))->complete();
        $client = $this->client($cloud);

        $client->dashboard('GET', '/user/clients');
        $ok = (new CloudStatus($this->options))->read()['lastCall'];
        $timingOut = $this->client(RecordedRemoteHttp::failing('cURL error 28: timed out'));
        $this->failure(fn () => $timingOut->dashboard('POST', '/x', []));
        $failed = (new CloudStatus($this->options))->read()['lastCall'];

        self::assertSame(['at', 'route', 'status', 'latencyMs', 'error'], array_keys($ok));
        self::assertSame('GET /user/clients', $ok['route']);
        self::assertSame(200, $ok['status']);
        self::assertNull($ok['error']);
        self::assertSame(['POST /x', 0, 'timeout'], [$failed['route'], $failed['status'], $failed['error']]);
        $stored = (string) $this->options->values[OptionNames::CLOUD_STATUS];
        foreach ([MockCloud::KEY_SECRET, MockCloud::WIDGET_SECRET, MockCloud::PROVIDER_KEY, 'Bearer'] as $secret) {
            self::assertStringNotContainsString($secret, $stored);
        }
        self::assertFalse($this->options->autoload[OptionNames::CLOUD_STATUS]);
    }

    public function testThePublicApiAnswerComesBackWithItsHeadersWhateverItsStatus(): void
    {
        $cloud = new MockCloud(self::NOW);
        $client = $this->client($cloud);

        $allowed = $client->publicGet('/health', ['Origin' => 'https://site.example.test']);
        $refused = $client->publicGet('/health', ['Origin' => 'https://other.example.test']);

        self::assertSame('https://site.example.test', $allowed->header('access-control-allow-origin'));
        self::assertSame(500, $refused->status);
        self::assertNull($refused->header('Access-Control-Allow-Origin'));
        self::assertArrayNotHasKey('Authorization', $cloud->requests[0]['headers'], 'The public API is anonymous.');
    }

    public function testASuspendedAnswerRecordsTheTenantAsSuspendedAndIsNotAnAuthFailure(): void
    {
        $cloud = (new MockCloud(self::NOW))->complete();
        $cloud->suspended = true;
        $client = $this->client($cloud);

        $failure = $this->failure(static fn (): mixed => $client->dashboard('GET', '/client/posts'));

        self::assertSame(CloudFailure::SUSPENDED, $failure->kind);
        self::assertSame('tenant_suspended', $failure->cloudCode);
        $status = new CloudStatus($this->options);
        self::assertTrue($status->tenantSuspended());
        self::assertSame(['status' => 'suspended', 'at' => self::NOW], $status->tenant());
        self::assertSame(0, $client->answered());
    }

    public function testAReadOnlyRefusalRecordsTheTenantAsReadOnlyAndKeepsTheCloudsWords(): void
    {
        $client = $this->client(RecordedRemoteHttp::answers(
            new RemoteResponse(403, '{"success":false,"code":"tenant_read_only","message":"No plan"}')
        ));

        $failure = $this->failure(static fn (): mixed => $client->dashboard('POST', '/x', []));

        self::assertSame(CloudFailure::READ_ONLY, $failure->kind);
        self::assertSame('tenant_read_only', $failure->cloudCode);
        self::assertSame('No plan', $failure->cloudMessage);
        $status = new CloudStatus($this->options);
        self::assertTrue($status->tenantReadOnly());
        self::assertFalse($status->tenantSuspended());
        self::assertSame(['status' => 'read_only', 'at' => self::NOW], $status->tenant());
    }

    public function testAServedAnswerClearsASuspensionButNotTheReadOnlyStatus(): void
    {
        $client = $this->client((new MockCloud(self::NOW))->complete());
        $status = new CloudStatus($this->options);

        $status->recordTenant(CloudStatus::TENANT_SUSPENDED, self::NOW - 60);
        $client->recordServed();
        self::assertSame(['status' => 'active', 'at' => self::NOW], $status->tenant());

        $status->recordTenant(CloudStatus::TENANT_READ_ONLY, self::NOW - 30);
        $client->recordServed();
        self::assertSame(['status' => 'read_only', 'at' => self::NOW - 30], $status->tenant());
    }

    public function testSuccessfulAnswersAreCountedButDoNotChangeTheTenantByThemselves(): void
    {
        $cloud = (new MockCloud(self::NOW))->complete();
        $client = $this->client($cloud);
        $status = new CloudStatus($this->options);
        $status->recordTenant(CloudStatus::TENANT_SUSPENDED, self::NOW - 60);

        // Whoami stays open to a suspended tenant: its answer proves nothing about the status.
        $client->dashboard('POST', '/client/' . MockCloud::CID . '/v1/integration/whoami', []);
        $client->publicGet('/health', []);

        self::assertSame(2, $client->answered());
        self::assertTrue($status->tenantSuspended());
        $client->recordTenant(CloudStatus::TENANT_ACTIVE);
        self::assertFalse($status->tenantSuspended());
    }

    private function client(RemoteHttp $http, bool $siteKey = true, bool $development = false): CloudClient
    {
        $key = $siteKey ? new SiteKey(MockCloud::KEY_ID, Secret::of(MockCloud::KEY_SECRET)) : null;

        return new CloudClient(
            $http,
            new CloudConnection(
                MockCloud::CID,
                MockCloud::DASHBOARD,
                MockCloud::PUBLIC_API,
                $key,
                Secret::of(MockCloud::WIDGET_SECRET)
            ),
            new CloudSigner(static fn (): int => self::NOW, static fn (): string => 'https://site.example.test'),
            new CloudStatus($this->options),
            static fn (): float => (float) self::NOW,
            !$development,
            $development
        );
    }

    /**
     * @param callable(): mixed $call
     */
    private function failure(callable $call): CloudFailure
    {
        try {
            $call();
        } catch (CloudFailure $failure) {
            return $failure;
        }
        self::fail('The call fails.');
    }
}
