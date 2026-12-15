<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Connection;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Admin\CloudLoginSetup;
use Quelora\Comments\Cloud\Connection\CloudConnectionStore;
use Quelora\Comments\Cloud\Connection\CloudDevOverrides;
use Quelora\Comments\Cloud\Connection\ConnectFailure;
use Quelora\Comments\Cloud\Connection\Connector;
use Quelora\Comments\Cloud\Http\CloudClients;
use Quelora\Comments\Cloud\Http\CloudSigner;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Legal\CloudTermsRequired;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\FakeAdminSite;
use Quelora\Comments\Tests\Unit\Doubles\FixedKeySource;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;
use Quelora\Comments\Tests\Unit\Doubles\TestTerms;

/**
 * Connect (specs/cloud-mode.md §4.3, §4.4) against the mock cloud: what is called, what is saved, and that a failure
 * saves nothing.
 */
final class ConnectorTest extends TestCase
{
    private const NOW = 1800000000;

    private InMemoryOptionStore $options;

    private string $environment = 'production';

    private bool $communityData = true;

    private FakeAdminSite $site;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
        TestTerms::accept($this->options);
        $this->options->values[OptionNames::CLIENT_ID] = MockCloud::CID;
        $this->site = new FakeAdminSite();
    }

    public function testAVersion2StringConnectsWithTheSiteKeyAndFetchesTheWidgetSecret(): void
    {
        $cloud = (new MockCloud(self::NOW))->complete();

        $result = $this->connector($cloud)->connect(MockCloud::v2String(), null);

        self::assertSame(
            [
                'cid' => MockCloud::CID,
                'cidAdopted' => false,
                'siteKey' => true,
                'dashboardApiUrl' => MockCloud::DASHBOARD,
                'publicApiUrl' => MockCloud::PUBLIC_API,
                'cloudSettings' => ['applied' => true],
            ],
            $result
        );
        self::assertSame(
            [
                'POST /v1/integration/config',
                'POST /v1/integration/secret',
                'GET /user/clients',
                'PUT /client/update-cid',
            ],
            $this->calls($cloud),
            'Connect fetches the config and the secret, then sets the login and CORS values, and calls nothing else.'
        );
        $saved = $this->store()->load(MockCloud::CID);
        self::assertNotNull($saved);
        self::assertSame(MockCloud::KEY_ID, $saved->siteKey?->keyId);
        self::assertSame(MockCloud::WIDGET_SECRET, $saved->widgetSecret->reveal());
        self::assertSame(MockCloud::PUBLIC_API, $saved->publicApiUrl);
        $status = (new CloudStatus($this->options))->read();
        self::assertSame('1', $status['apiVersion']);
        self::assertTrue($status['capabilities']['privacy']);
        self::assertSame(
            'https://cloud-dashboard.example.test',
            (new CloudStatus($this->options))->dashboardUrl(),
            'The cloud dashboard\'s address, for the links of what the cloud manages (D100).'
        );
    }

    public function testConnectSetsTheSitesLoginAndCorsValuesAndKeepsTheRest(): void
    {
        $cloud = (new MockCloud(self::NOW))->complete();
        $before = $cloud->admin->config;

        $this->connector($cloud)->connect(MockCloud::v2String(), null);

        $config = $cloud->admin->config;
        self::assertSame(
            [
                'loginUrl' => 'https://site.example.test/wp-login.php',
                'logoutUrl' => 'https://site.example.test/wp-login.php?action=logout',
                'registrationUrl' => '',
                'queloraSession' => false,
            ] + $before['login'],
            $config['login'],
            'External session with the WordPress screens; the widget secret and the providers stay the cloud\'s.'
        );
        self::assertSame(
            ['enabled' => true, 'allowedOrigins' => ['https://cloud-site.example.test', 'https://site.example.test']],
            $config['cors']
        );
        unset($config['login'], $config['cors'], $before['login'], $before['cors']);
        self::assertSame($before, $config, 'Every other module is kept as the cloud holds it.');
        self::assertSame(1, $this->site->saves, 'The widget\'s configuration version changes.');
    }

    public function testALoginValuesFailureKeepsTheConnectionAndSaysSo(): void
    {
        $cloud = (new MockCloud(self::NOW))->complete();
        // A module outside the cloud's list makes the cloud refuse every save of the client (`Client.js`).
        $cloud->admin->config['modeDiscovery'] = ['enabled' => false];

        $result = $this->connector($cloud)->connect(MockCloud::v2String(), null);

        self::assertSame(['applied' => false, 'code' => 'http_500'], $result['cloudSettings']);
        self::assertNotNull($this->store()->load(MockCloud::CID), 'The switch sets the values again.');
        self::assertSame(0, $this->site->saves);
    }

    public function testTheOlderStringConnectsWithTodaysCloud(): void
    {
        $cloud = new MockCloud(self::NOW);

        $result = $this->connector($cloud)->connect(MockCloud::legacyString(), null);

        self::assertFalse($result['siteKey']);
        self::assertSame(MockCloud::PUBLIC_API, $result['publicApiUrl'], 'From today\'s `apiUrl`.');
        self::assertSame(['applied' => false, 'code' => 'site_key_missing'], $result['cloudSettings']);
        self::assertCount(1, $cloud->requests, 'Without a site key the login values are not even tried.');
        $saved = $this->store()->load(MockCloud::CID);
        self::assertNotNull($saved);
        self::assertNull($saved->siteKey);
        self::assertSame(MockCloud::WIDGET_SECRET, $saved->widgetSecret->reveal());
    }

    public function testAnOlderStringWithThePublicApiUrlAsksForTheDashboardApiUrl(): void
    {
        $cloud = new MockCloud(self::NOW);

        $failure = $this->failure($cloud, MockCloud::legacyString(MockCloud::PUBLIC_API));

        self::assertSame(ConnectFailure::DASHBOARD_URL_NEEDED, $failure->reason);
        self::assertSame(MockCloud::PUBLIC_API, $failure->detail);
        self::assertFalse($this->store()->isConnected());

        $string = MockCloud::legacyString(MockCloud::PUBLIC_API);
        $result = $this->connector($cloud)->connect($string, MockCloud::DASHBOARD);

        self::assertSame(MockCloud::DASHBOARD, $result['dashboardApiUrl']);
        self::assertSame(MockCloud::PUBLIC_API, $result['publicApiUrl']);
    }

    public function testRefusedCredentialsSaveNothing(): void
    {
        $failure = $this->failure(new MockCloud(self::NOW), MockCloud::legacyString(MockCloud::DASHBOARD, 'wrong'));
        $v2 = $this->failure((new MockCloud(self::NOW))->complete(), MockCloud::v2String(str_repeat('A', 43)));

        self::assertSame(ConnectFailure::CREDENTIALS_REFUSED, $failure->reason);
        self::assertSame(ConnectFailure::CREDENTIALS_REFUSED, $v2->reason);
        self::assertSame(
            [OptionNames::CLOUD_TERMS, OptionNames::CLIENT_ID, OptionNames::CLOUD_STATUS],
            array_keys($this->options->values)
        );
    }

    public function testNothingIsSentOrSavedBeforeTheTermsAreAccepted(): void
    {
        unset($this->options->values[OptionNames::CLOUD_TERMS]);
        $cloud = (new MockCloud(self::NOW))->complete();

        try {
            $this->connector($cloud)->connect(MockCloud::v2String(), null);
            self::fail('The terms are not accepted.');
        } catch (CloudTermsRequired $required) {
            self::assertSame(CloudTermsRequired::CODE, $required->getMessage());
        }

        self::assertSame([], $this->calls($cloud), 'Not even the credentials check leaves the site.');
        self::assertSame([OptionNames::CLIENT_ID], array_keys($this->options->values));

        TestTerms::accept($this->options);
        $this->connector($cloud)->connect(MockCloud::v2String(), null);
        self::assertNotNull($this->store()->load(MockCloud::CID));
    }

    public function testAnUnknownCidIsNamed(): void
    {
        $this->options->values[OptionNames::CLIENT_ID] = 'QU-OTHERSIT-ABCDE';
        $this->communityData = false;
        $string = MockCloud::DASHBOARD . ':QU-OTHERSIT-ABCDE:' . MockCloud::WIDGET_SECRET;

        self::assertSame(ConnectFailure::CID_UNKNOWN, $this->failure(new MockCloud(self::NOW), $string)->reason);
    }

    public function testAStringForAnotherCidIsRefusedBeforeAnyCallWhenTheSiteHasData(): void
    {
        $this->options->values[OptionNames::CLIENT_ID] = 'QU-OTHERSIT-ABCDE';
        $cloud = new MockCloud(self::NOW);

        self::assertSame(ConnectFailure::CID_MISMATCH, $this->failure($cloud, MockCloud::legacyString())->reason);
        self::assertSame([], $cloud->requests);
        self::assertSame('QU-OTHERSIT-ABCDE', $this->options->values[OptionNames::CLIENT_ID]);
    }

    public function testAFreshSiteAdoptsTheCloudCid(): void
    {
        $this->options->values[OptionNames::CLIENT_ID] = 'QU-OTHERSIT-ABCDE';
        $this->communityData = false;

        $result = $this->connector(new MockCloud(self::NOW))->connect(MockCloud::legacyString(), null);

        self::assertTrue($result['cidAdopted']);
        self::assertSame(MockCloud::CID, $this->options->values[OptionNames::CLIENT_ID]);
        self::assertTrue($this->options->autoload[OptionNames::CLIENT_ID]);
    }

    public function testAVersion2StringAgainstACloudWithoutSiteKeysSavesNothing(): void
    {
        $cloud = (new MockCloud(self::NOW))->withIntegrationAdditions();

        $failure = $this->failure($cloud, MockCloud::v2String());

        self::assertSame(ConnectFailure::CREDENTIALS_REFUSED, $failure->reason);
        self::assertFalse($this->store()->isConnected());
    }

    public function testWithoutTheSecretRouteAVersion2StringSavesNothing(): void
    {
        $cloud = (new MockCloud(self::NOW))->complete()->withoutSecretRoute();

        $failure = $this->failure($cloud, MockCloud::v2String());

        self::assertSame(ConnectFailure::WIDGET_SECRET_UNAVAILABLE, $failure->reason);
        self::assertCount(2, $cloud->requests);
        self::assertFalse($this->store()->isConnected());
    }

    public function testAnUnreachableCloudSavesNothingAndKeepsTheRetryAfter(): void
    {
        $limited = (new MockCloud(self::NOW))->failWith(429, '{"success":false}', ['Retry-After' => '12']);

        $failure = $this->failure($limited, MockCloud::legacyString());
        $timeout = $this->failure((new MockCloud(self::NOW))->unreachable(), MockCloud::legacyString());

        self::assertSame(ConnectFailure::UNAVAILABLE, $failure->reason);
        self::assertSame(12, $failure->cloud?->retryAfter);
        self::assertSame(ConnectFailure::UNAVAILABLE, $timeout->reason);
        self::assertSame('timeout', $timeout->cloud?->errorCode);
        self::assertFalse($this->store()->isConnected());
    }

    public function testAMalformedStringCallsNothing(): void
    {
        $cloud = new MockCloud(self::NOW);

        $failure = $this->failure($cloud, 'https://cloud.example.test:not-a-cid:secret');

        self::assertSame(ConnectFailure::INVALID_STRING, $failure->reason);
        self::assertSame('cid', $failure->detail);
        self::assertSame([], $cloud->requests);
    }

    public function testHttpAndPrivateHostsAreAcceptedOnlyOnDevelopmentEnvironments(): void
    {
        $string = 'http://cloud.example.test:' . MockCloud::CID . ':' . MockCloud::WIDGET_SECRET;

        self::assertSame(ConnectFailure::INVALID_STRING, $this->failure(new MockCloud(self::NOW), $string)->reason);
        $this->environment = 'local';
        $cloud = new MockCloud(self::NOW);
        $invalid = $this->failure($cloud, MockCloud::legacyString(), MockCloud::DASHBOARD . '/../x');
        $this->connector($cloud)->connect(MockCloud::legacyString(), null);

        self::assertSame(ConnectFailure::INVALID_DASHBOARD_URL, $invalid->reason);

        self::assertFalse(end($cloud->requests)['publicOnly'], 'Development clouds run on private hosts.');
    }

    private function failure(MockCloud $cloud, string $string, ?string $dashboardApiUrl = null): ConnectFailure
    {
        try {
            $this->connector($cloud)->connect($string, $dashboardApiUrl);
        } catch (ConnectFailure $failure) {
            return $failure;
        }
        self::fail('Connect fails.');
    }

    private function connector(MockCloud $cloud): Connector
    {
        $status = new CloudStatus($this->options);

        return new Connector(
            $this->store(),
            new CloudClients(
                $cloud,
                new CloudSigner(static fn (): int => self::NOW, static fn (): string => 'https://site.example.test'),
                $status,
                $this->dev(),
                static fn (): float => (float) self::NOW
            ),
            $status,
            $this->dev(),
            new ClientId($this->options),
            fn (): bool => $this->communityData,
            TestTerms::of($this->options),
            new CloudLoginSetup($this->site)
        );
    }

    /**
     * The calls the mock cloud received, as `METHOD path` with the `/client/{cid}` prefix of the integration routes
     * left out.
     *
     * @return list<string>
     */
    private function calls(MockCloud $cloud): array
    {
        return array_map(
            static fn (array $request): string => $request['method'] . ' ' . str_replace(
                '/client/' . MockCloud::CID . '/v1',
                '/v1',
                (string) parse_url($request['url'], PHP_URL_PATH)
            ),
            $cloud->requests
        );
    }

    private function store(): CloudConnectionStore
    {
        return new CloudConnectionStore($this->options, new SecretCipher(FixedKeySource::vectorKey()), $this->dev());
    }

    private function dev(): CloudDevOverrides
    {
        return new CloudDevOverrides($this->options, fn (): string => $this->environment);
    }
}
