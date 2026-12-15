<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Http;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;

/**
 * CloudStatus's tenant status and plan (decisions D150 and D154, bridge contract v1 §6, §7 items 7, 8 and 18).
 */
final class CloudStatusTest extends TestCase
{
    private InMemoryOptionStore $options;

    private CloudStatus $status;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
        $this->status = new CloudStatus($this->options);
    }

    public function testTheTenantIsUnknownUntilRecorded(): void
    {
        self::assertNull($this->status->tenant());
        self::assertFalse($this->status->tenantSuspended());
    }

    public function testTheTenantStatusIsRecordedOnlyWhenItChanges(): void
    {
        $this->status->recordTenant(CloudStatus::TENANT_SUSPENDED, 100);
        $this->status->recordTenant(CloudStatus::TENANT_SUSPENDED, 200);

        self::assertSame(['status' => 'suspended', 'at' => 100], $this->status->tenant());
        self::assertTrue($this->status->tenantSuspended());

        $this->status->recordTenant(CloudStatus::TENANT_ACTIVE, 300);

        self::assertSame(['status' => 'active', 'at' => 300], $this->status->tenant());
        self::assertFalse($this->status->tenantSuspended());
    }

    public function testAReadOnlyTenantIsRecordedAndIsNotASuspension(): void
    {
        $this->status->recordTenant(CloudStatus::TENANT_READ_ONLY, 100);

        self::assertSame(['status' => 'read_only', 'at' => 100], $this->status->tenant());
        self::assertTrue($this->status->tenantReadOnly());
        self::assertFalse($this->status->tenantSuspended());

        $this->status->recordTenant(CloudStatus::TENANT_ACTIVE, 200);

        self::assertFalse($this->status->tenantReadOnly(), 'Whoami says the plan came back.');
    }

    public function testAServedRouteTakesTheTenantOutOfSuspensionOnly(): void
    {
        $this->status->recordServed(50);
        self::assertSame(['status' => 'active', 'at' => 50], $this->status->tenant(), 'Unknown: active (D150).');

        $this->status->recordTenant(CloudStatus::TENANT_SUSPENDED, 100);
        $this->status->recordServed(150);
        self::assertSame(['status' => 'active', 'at' => 150], $this->status->tenant(), 'Suspended: active (D150).');

        $this->status->recordTenant(CloudStatus::TENANT_READ_ONLY, 200);
        $this->status->recordServed(250);
        self::assertSame(
            ['status' => 'read_only', 'at' => 200],
            $this->status->tenant(),
            'Read-only tenants are served the sync and admin routes too: the answer says nothing of the plan (D154).'
        );
    }

    public function testAnUnknownTenantStatusIsIgnored(): void
    {
        $this->status->recordTenant(CloudStatus::TENANT_SUSPENDED, 100);
        $this->status->recordTenant('deleted', 200);

        self::assertTrue($this->status->tenantSuspended());
    }

    public function testForgettingTheTenantKeepsTheRest(): void
    {
        $this->status->recordCall('GET /x', 200, 5, null, 50);
        $this->status->recordTenant(CloudStatus::TENANT_SUSPENDED, 100);

        $this->status->forgetTenant();

        self::assertNull($this->status->tenant());
        self::assertSame('GET /x', $this->status->read()['lastCall']['route']);
    }

    public function testThePlansModulesAndLimitsAreStoredFromTheCapabilities(): void
    {
        $this->status->recordIntegration([
            'privacy' => true,
            'modules' => ['advertising', 'surveys', 'surveys', 'Bad Key', 42, 'liveMode', '_x'],
            'limits' => ['sites' => 3, 'liveConnections' => 500, 'negative' => -1, 'float' => 1.5, 'text' => '9'],
        ], '1');

        self::assertSame([
            'modules' => ['advertising', 'surveys', 'liveMode'],
            'limits' => ['sites' => 3, 'liveConnections' => 500],
        ], $this->status->plan());
        self::assertSame(
            ['advertising', 'surveys', 'liveMode'],
            json_decode((string) $this->options->get(OptionNames::CLOUD_STATUS), true)['plan']['modules']
        );
        self::assertTrue($this->status->offersPrivacy(), 'The rest of the capabilities is kept.');
    }

    public function testTheEnterpriseModulesTheCloudReportedAreKnown(): void
    {
        self::assertFalse($this->status->offersModule('gamification'), 'Nothing recorded.');
        $this->status->recordIntegration(['enterpriseModules' => ['advertising', 'gamification']], '1');
        self::assertTrue($this->status->offersModule('gamification'));
        self::assertFalse($this->status->offersModule('resilience'));
        self::assertFalse($this->status->offersModule('Gamification'), 'Exact keys only.');
        $this->status->recordIntegration(['enterpriseModules' => 'gamification'], '1');
        self::assertFalse($this->status->offersModule('gamification'), 'Not a list.');
    }

    public function testNoPlanWhenTheCloudReportsNeitherModulesNorLimits(): void
    {
        $this->status->recordIntegration(['privacy' => true], '1');

        self::assertNull($this->status->plan());
    }

    public function testAPlanWithOnlyLimitsHasNoModules(): void
    {
        $this->status->recordIntegration(['limits' => ['comments_per_month' => 10000]], '1');

        self::assertSame(['modules' => [], 'limits' => ['comments_per_month' => 10000]], $this->status->plan());
    }
}
