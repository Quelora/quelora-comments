<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Connection;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Connection\CloudConnection;
use Quelora\Comments\Cloud\Connection\CloudDevOverrides;
use Quelora\Comments\Cloud\Connection\ConnectionTest;
use Quelora\Comments\Cloud\Connection\SiteKey;
use Quelora\Comments\Cloud\Http\CloudClients;
use Quelora\Comments\Cloud\Http\CloudSigner;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Legal\CloudTermsRequired;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;
use Quelora\Comments\Tests\Unit\Doubles\TestTerms;

/**
 * Test connection (specs/cloud-mode.md §4.4): it proves the key, the `cid`, CORS for the site's origin and the token
 * signature, against the mock cloud with and without the cloud items it needs.
 */
final class ConnectionTestTest extends TestCase
{
    private const NOW = 1800000000;

    private InMemoryOptionStore $options;

    private string $origin = 'https://site.example.test';

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
        TestTerms::accept($this->options);
    }

    public function testEveryStepPassesAgainstACompleteCloud(): void
    {
        $cloud = (new MockCloud(self::NOW))->complete();

        $result = $this->test($cloud)->run($this->connection(true));

        self::assertSame(
            [
                'success' => true,
                'complete' => true,
                'steps' => [
                    ['id' => 'whoami', 'status' => 'pass', 'code' => 'ok'],
                    ['id' => 'config', 'status' => 'pass', 'code' => 'ok'],
                    ['id' => 'cors', 'status' => 'pass', 'code' => 'ok'],
                    ['id' => 'token', 'status' => 'pass', 'code' => 'ok'],
                ],
            ],
            $result
        );
        $cors = $cloud->requestsTo('/health')[0];
        self::assertSame($this->origin, $cors['headers']['Origin']);
        self::assertSame(MockCloud::CID, $cors['headers']['X-Client-Id']);
        $stored = (new CloudStatus($this->options))->read()['lastTest'];
        self::assertSame(self::NOW, $stored['at']);
        self::assertTrue($stored['complete']);
    }

    public function testNothingIsSentBeforeTheTermsAreAccepted(): void
    {
        $cloud = (new MockCloud(self::NOW))->complete();
        unset($this->options->values[OptionNames::CLOUD_TERMS]);

        try {
            $this->test($cloud)->run($this->connection(true));
            self::fail('The terms are not accepted.');
        } catch (CloudTermsRequired) {
            self::assertSame([], $cloud->requests);
            self::assertNull((new CloudStatus($this->options))->read()['lastTest'] ?? null);
        }

        TestTerms::accept($this->options);
        self::assertTrue($this->test($cloud)->run($this->connection(true))['complete']);
    }

    public function testAWrongKeyFailsWhoami(): void
    {
        $cloud = (new MockCloud(self::NOW))->complete();
        $connection = new CloudConnection(
            MockCloud::CID,
            MockCloud::DASHBOARD,
            MockCloud::PUBLIC_API,
            new SiteKey(MockCloud::KEY_ID, Secret::of(str_repeat('B', 43))),
            Secret::of(MockCloud::WIDGET_SECRET)
        );

        $steps = $this->steps($this->test($cloud)->run($connection));

        self::assertSame(['fail', 'credentials_refused'], $steps['whoami']);
        self::assertSame(['fail', 'credentials_refused'], $steps['config']);
        self::assertSame(['skip', 'needs_whoami'], $steps['token']);
    }

    public function testAWidgetSecretTheCloudDoesNotHoldFailsTheTokenStep(): void
    {
        $cloud = (new MockCloud(self::NOW, 'another-synthetic-widget-secret'))->complete();

        $result = $this->test($cloud)->run($this->connection(true));

        self::assertFalse($result['success']);
        self::assertSame(['fail', 'widget_secret_refused'], $this->steps($result)['token']);
    }

    public function testAnOriginTheCloudDoesNotAllowFailsCors(): void
    {
        $cloud = (new MockCloud(self::NOW))->complete();
        $this->origin = 'https://elsewhere.example.test';

        $steps = $this->steps($this->test($cloud)->run($this->connection(true)));

        self::assertSame(['fail', 'origin_refused'], $steps['cors']);
    }

    public function testAnOlderConnectionAgainstTodaysCloudProvesWhatItCan(): void
    {
        $cloud = new MockCloud(self::NOW);

        $result = $this->test($cloud)->run($this->connection(false));

        self::assertTrue($result['success']);
        self::assertFalse($result['complete']);
        self::assertSame(
            [
                'whoami' => ['skip', 'no_site_key'],
                'config' => ['pass', 'ok'],
                'cors' => ['pass', 'ok'],
                'token' => ['pass', 'verified_by_config'],
            ],
            $this->steps($result)
        );
        self::assertSame([], $cloud->requestsTo('/whoami'), 'No whoami without a key.');
    }

    public function testAVersion2ConnectionAgainstACloudWithoutWhoamiSaysSo(): void
    {
        $cloud = (new MockCloud(self::NOW))->withSiteKeys()->withIntegrationAdditions();

        $steps = $this->steps($this->test($cloud)->run($this->connection(true)));

        self::assertSame(['fail', 'whoami_unavailable'], $steps['whoami']);
        self::assertSame(['pass', 'ok'], $steps['config']);
        self::assertSame(['skip', 'needs_whoami'], $steps['token']);
    }

    public function testAnUnreachableCloudFailsEveryStepItCalls(): void
    {
        $cloud = (new MockCloud(self::NOW))->complete()->unreachable();

        $steps = $this->steps($this->test($cloud)->run($this->connection(true)));

        self::assertSame(['fail', 'unavailable'], $steps['whoami']);
        self::assertSame(['fail', 'unavailable'], $steps['config']);
        self::assertSame(['fail', 'unavailable'], $steps['cors']);
    }

    public function testWhoamiRecordsTheTenantStatusAndASuspendedTenantStillPasses(): void
    {
        $cloud = (new MockCloud(self::NOW))->complete();
        $cloud->suspended = true;
        $cloud->capabilityExtras = ['modules' => ['surveys'], 'limits' => ['sites' => 2]];

        $result = $this->test($cloud)->run($this->connection(true));

        $status = new CloudStatus($this->options);
        self::assertTrue($status->tenantSuspended());
        self::assertSame(['modules' => ['surveys'], 'limits' => ['sites' => 2]], $status->plan());
        self::assertTrue($result['complete'], 'Whoami, the config and the public health stay open (contract v1 §4).');

        $cloud->suspended = false;
        $this->test($cloud)->run($this->connection(true));

        self::assertSame(['status' => 'active', 'at' => self::NOW], $status->tenant());
    }

    public function testWhoamiRecordsAReadOnlyTenantWhichPassesAndIsTheOneAnswerThatClearsIt(): void
    {
        $cloud = (new MockCloud(self::NOW))->complete();
        $cloud->readOnly = true;

        $result = $this->test($cloud)->run($this->connection(true));

        $status = new CloudStatus($this->options);
        self::assertTrue($status->tenantReadOnly());
        self::assertSame('pass', $result['steps'][0]['status'], 'The key is fine.');
        self::assertTrue($result['complete'], 'Every route the test calls stays open (contract v1 §7 item 18).');

        $cloud->readOnly = false;
        $this->test($cloud)->run($this->connection(true));

        self::assertSame(['status' => 'active', 'at' => self::NOW], $status->tenant(), 'A plan again (D154).');
    }

    public function testTheStatusHoldsNoSecret(): void
    {
        $this->test((new MockCloud(self::NOW))->complete())->run($this->connection(true));

        $stored = (string) $this->options->values[OptionNames::CLOUD_STATUS];
        foreach ([MockCloud::KEY_SECRET, MockCloud::WIDGET_SECRET, 'eyJ'] as $secret) {
            self::assertStringNotContainsString($secret, $stored);
        }
    }

    /**
     * @param array{steps: list<array{id: string, status: string, code: string}>} $result
     * @return array<string, array{string, string}>
     */
    private function steps(array $result): array
    {
        $steps = [];
        foreach ($result['steps'] as $step) {
            $steps[$step['id']] = [$step['status'], $step['code']];
        }

        return $steps;
    }

    private function connection(bool $siteKey): CloudConnection
    {
        return new CloudConnection(
            MockCloud::CID,
            MockCloud::DASHBOARD,
            MockCloud::PUBLIC_API,
            $siteKey ? new SiteKey(MockCloud::KEY_ID, Secret::of(MockCloud::KEY_SECRET)) : null,
            Secret::of(MockCloud::WIDGET_SECRET)
        );
    }

    private function test(MockCloud $cloud): ConnectionTest
    {
        $status = new CloudStatus($this->options);
        $clients = new CloudClients(
            $cloud,
            new CloudSigner(static fn (): int => self::NOW, static fn (): string => 'https://site.example.test'),
            $status,
            new CloudDevOverrides($this->options, static fn (): string => 'production'),
            static fn (): float => (float) self::NOW
        );

        return new ConnectionTest(
            $clients,
            $status,
            fn (): string => $this->origin,
            static fn (): int => self::NOW,
            TestTerms::of($this->options)
        );
    }
}
