<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\SiteVerification;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Connection\CloudConnection;
use Quelora\Comments\Cloud\Connection\CloudDevOverrides;
use Quelora\Comments\Cloud\Connection\ConnectionTest;
use Quelora\Comments\Cloud\Connection\SiteKey;
use Quelora\Comments\Cloud\Http\CloudClients;
use Quelora\Comments\Cloud\Http\CloudSigner;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\SiteVerification\SiteClaimRelay;
use Quelora\Comments\Cloud\SiteVerification\SiteVerification;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;
use Quelora\Comments\Tests\Unit\Doubles\TestTerms;

/**
 * The site claim relayed by the cloud (decision D156, bridge contract point 21), read by Test connection against the
 * mock cloud: a pending claim is served, `pending: false` stops it, whoami's flag spares the call, and a failure never
 * touches the pasted token.
 */
final class SiteClaimRelayTest extends TestCase
{
    private const NOW = 1800000000;

    private const PASTED = 'pastedTokenAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    private const RELAYED = 'relayed_Token-BBBBBBBBBBBBBBBBBBBBBBBBBBBB';

    private const ROUTE = '/v1/integration/site-verification';

    private InMemoryOptionStore $options;

    private SiteVerification $verification;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
        TestTerms::accept($this->options);
        $this->verification = new SiteVerification($this->options, static fn (): int => self::NOW);
        $this->verification->paste(self::PASTED);
    }

    public function testAPendingClaimIsRelayedAndWins(): void
    {
        $cloud = (new MockCloud(self::NOW))->complete();
        $cloud->siteClaim = ['token' => self::RELAYED, 'expiresAt' => gmdate('Y-m-d\TH:i:s.000\Z', self::NOW + 7200)];

        $result = $this->test($cloud)->run($this->connection());

        self::assertTrue($result['complete'], 'The claim is not a step of the test.');
        self::assertSame(
            ['token' => self::RELAYED, 'source' => 'relayed', 'expiresAt' => self::NOW + 7200],
            $this->verification->active()
        );
        $request = $cloud->requestsTo(self::ROUTE)[0];
        self::assertSame('GET', $request['method']);
        self::assertStringStartsWith('Bearer ', $request['headers']['Authorization']);
        $status = (string) json_encode($this->options->values[OptionNames::CLOUD_STATUS] ?? null);
        self::assertStringNotContainsString(self::RELAYED, $status, 'The status never records the token.');
    }

    public function testAnOffsetDateIsRead(): void
    {
        $cloud = (new MockCloud(self::NOW))->complete();
        $later = gmdate('Y-m-d\TH:i:s', self::NOW + 3600) . '+00:00';
        $cloud->siteClaim = ['token' => self::RELAYED, 'expiresAt' => $later];

        $this->test($cloud)->run($this->connection());

        self::assertSame(self::NOW + 3600, $this->verification->active()['expiresAt'] ?? null);
    }

    public function testWhoamiSayingNoClaimSparesTheCallAndStopsTheRelayedToken(): void
    {
        $this->verification->relay(self::RELAYED, self::NOW + 3600);
        $cloud = (new MockCloud(self::NOW))->complete();

        $this->test($cloud)->run($this->connection());

        self::assertSame([], $cloud->requestsTo(self::ROUTE));
        self::assertSame(self::PASTED, $this->verification->active()['token'] ?? null);
    }

    public function testNotPendingStopsTheRelayedToken(): void
    {
        $this->verification->relay(self::RELAYED, self::NOW + 3600);
        $cloud = (new MockCloud(self::NOW))->complete();
        // A cloud whose whoami does not carry the flag yet is asked.
        $cloud->whoamiWithoutSiteClaim = true;

        $this->test($cloud)->run($this->connection());

        self::assertCount(1, $cloud->requestsTo(self::ROUTE));
        self::assertSame(self::PASTED, $this->verification->active()['token'] ?? null);
    }

    public function testARefusedKeyStopsTheRelayedTokenButNotThePastedOne(): void
    {
        foreach (
            [
                [401, ['success' => false, 'code' => 'site_key_expired', 'message' => 'Expired']],
                [403, ['success' => false, 'code' => 'site_key_scope', 'message' => 'Wrong client']],
                [403, ['success' => false, 'message' => 'Forbidden']],
            ] as [$status, $body]
        ) {
            $this->verification->relay(self::RELAYED, self::NOW + 3600);
            $cloud = (new MockCloud(self::NOW))->complete();
            $cloud->siteClaim = ['token' => self::RELAYED, 'expiresAt' => '2027-01-16T08:00:00Z'];
            $cloud->siteClaimFailure = [$status, $body];

            $this->test($cloud)->run($this->connection());

            self::assertSame(self::PASTED, $this->verification->active()['token'] ?? null, (string) $status);
        }
    }

    public function testAnUnavailableCloudChangesNothing(): void
    {
        $this->verification->relay(self::RELAYED, self::NOW + 3600);
        foreach (
            [
                [503, ['success' => false, 'message' => 'Unavailable']],
                [404, ['success' => false, 'message' => 'Not found']],
                [403, ['success' => false, 'code' => 'tenant_suspended', 'message' => 'Suspended']],
            ] as [$status, $body]
        ) {
            $cloud = (new MockCloud(self::NOW))->complete();
            $cloud->siteClaim = ['token' => self::RELAYED, 'expiresAt' => '2027-01-16T08:00:00Z'];
            $cloud->siteClaimFailure = [$status, $body];

            $this->test($cloud)->run($this->connection());

            self::assertSame(self::RELAYED, $this->verification->active()['token'] ?? null, (string) $status);
        }
    }

    public function testAnAnswerOutsideTheContractChangesNothing(): void
    {
        $relay = new SiteClaimRelay($this->verification);
        $later = gmdate('Y-m-d\TH:i:s\Z', self::NOW + 3600);
        $answers = [
            ['success' => true, 'pending' => true, 'token' => 'short', 'expiresAt' => $later],
            ['success' => true, 'pending' => true, 'token' => self::RELAYED . '=', 'expiresAt' => $later],
            ['success' => true, 'pending' => true, 'token' => self::RELAYED, 'expiresAt' => 'tomorrow'],
            ['success' => true, 'pending' => true, 'token' => self::RELAYED, 'expiresAt' => self::NOW + 3600],
            ['success' => true, 'pending' => true, 'token' => self::RELAYED],
            ['success' => true, 'pending' => 'yes', 'token' => self::RELAYED, 'expiresAt' => $later],
            ['success' => true],
        ];

        foreach ($answers as $answer) {
            self::assertSame(SiteClaimRelay::FAILED, $relay->apply($answer), (string) json_encode($answer));
        }
        self::assertSame(self::PASTED, $this->verification->active()['token'] ?? null);
    }

    public function testAnExpiredClaimIsNotServed(): void
    {
        $relay = new SiteClaimRelay($this->verification);

        $relay->apply([
            'success' => true,
            'pending' => true,
            'token' => self::RELAYED,
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', self::NOW - 1),
        ]);

        self::assertSame(self::PASTED, $this->verification->active()['token'] ?? null);
    }

    public function testWithoutASiteKeyNothingIsAsked(): void
    {
        $cloud = (new MockCloud(self::NOW))->complete();
        $cloud->siteClaim = ['token' => self::RELAYED, 'expiresAt' => '2027-01-16T08:00:00Z'];
        $connection = new CloudConnection(
            MockCloud::CID,
            MockCloud::DASHBOARD,
            MockCloud::PUBLIC_API,
            null,
            Secret::of(MockCloud::WIDGET_SECRET)
        );

        $this->test($cloud)->run($connection);

        self::assertSame([], $cloud->requestsTo(self::ROUTE));
        self::assertSame(self::PASTED, $this->verification->active()['token'] ?? null);
    }

    private function connection(): CloudConnection
    {
        return new CloudConnection(
            MockCloud::CID,
            MockCloud::DASHBOARD,
            MockCloud::PUBLIC_API,
            new SiteKey(MockCloud::KEY_ID, Secret::of(MockCloud::KEY_SECRET)),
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
            static fn (): string => 'https://site.example.test',
            static fn (): int => self::NOW,
            TestTerms::of($this->options),
            new SiteClaimRelay($this->verification)
        );
    }
}
