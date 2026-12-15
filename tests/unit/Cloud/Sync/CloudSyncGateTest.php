<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Sync;

use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Legal\CloudTermsRequired;
use Quelora\Comments\Cloud\Seo\CloudSeoRefreshJob;
use Quelora\Comments\Cloud\Sync\CloudBackfillJob;
use Quelora\Comments\Cloud\Sync\CloudPostStatusJob;
use Quelora\Comments\Cloud\Sync\CloudPostUpsertJob;
use Quelora\Comments\Cloud\Sync\CloudProfileEraseJob;
use Quelora\Comments\Cloud\Sync\CloudProfileUpsertJob;
use Quelora\Comments\Cloud\Sync\CloudSyncApi;
use Quelora\Comments\Cloud\Sync\CloudSyncGate;
use Quelora\Comments\Cloud\Sync\CloudSyncJobs;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\RetryLater;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;
use Quelora\Comments\Tests\Unit\Doubles\TestTerms;

/**
 * What every cloud sync job does around its calls (specs/cloud-mode.md §6.4): nothing outside cloud mode, nothing
 * that sends site data without the accepted terms (decision D149), a pause when the cloud refuses the key, a wait and
 * the tenant's status when it is suspended (decision D150), nothing held for a read-only tenant (decision D154), the
 * cloud's `Retry-After` honoured.
 */
final class CloudSyncGateTest extends CloudSyncTestCase
{
    public function testNothingLeavesASiteThatIsNotInCloudMode(): void
    {
        foreach ([CloudMode::LOCAL, CloudMode::MIGRATING] as $mode) {
            $this->options->values[OptionNames::MODE] = $mode;
            $ran = false;

            $this->gate()->run(static function () use (&$ran): void {
                $ran = true;
            });
            (new CloudPostStatusJob($this->gate()))->handle(
                CloudPostStatusJob::payload(str_repeat('a', 24), true),
                $this->deadline()
            );

            self::assertFalse($ran, $mode);
            self::assertFalse($this->gate()->open(), $mode);
        }
        self::assertSame([], $this->cloud->requests);
    }

    public function testNoSiteDataIsSentWithoutTheAcceptedTerms(): void
    {
        unset($this->options->values[OptionNames::CLOUD_TERMS]);
        $ran = false;

        try {
            $this->gate()->run(static function () use (&$ran): void {
                $ran = true;
            });
            self::fail('The terms are not accepted.');
        } catch (RetryLater $later) {
            self::assertSame(CloudSyncGate::TERMS_WAIT_MS, $later->delayMs, 'The job waits; it is not dropped.');
            self::assertInstanceOf(CloudTermsRequired::class, $later->getPrevious());
        }
        try {
            (new CloudPostStatusJob($this->gate()))->handle(
                CloudPostStatusJob::payload(str_repeat('a', 24), true),
                $this->deadline()
            );
            self::fail('A post\'s trash state is site data.');
        } catch (RetryLater) {
        }

        self::assertFalse($ran);
        self::assertSame([], $this->cloud->requests);
        self::assertFalse($this->pause()->isPaused(), 'Not the pause of a refused key.');

        // The erasure and the reads send no new site data: they run.
        $this->gate()->run(static function () use (&$ran): void {
            $ran = true;
        }, false);
        self::assertTrue($ran);

        TestTerms::accept($this->options);
        $this->gate()->run(static fn (CloudSyncApi $api) => $api->upsertPosts([['nodeId' => 'post-1']]));
        self::assertCount(1, $this->calls());
        self::assertStringEndsWith('/nodes/batch-upsert', $this->calls()[0]);
    }

    public function testTheHeldJobsAreThoseThatSendSiteData(): void
    {
        self::assertSame(
            [CloudPostUpsertJob::TYPE, CloudPostStatusJob::TYPE, CloudProfileUpsertJob::TYPE, CloudBackfillJob::TYPE],
            CloudSyncJobs::SENDING
        );
        self::assertSame([], array_diff(CloudSyncJobs::SENDING, CloudSyncJobs::TYPES));
        self::assertSame(
            [CloudProfileEraseJob::TYPE, CloudSeoRefreshJob::TYPE],
            array_values(array_diff(CloudSyncJobs::TYPES, CloudSyncJobs::SENDING))
        );
    }

    public function testARefusedKeyPausesTheCloudJobs(): void
    {
        $this->cloud->revokeKey();

        try {
            $this->gate()->run(static fn (CloudSyncApi $api) => $api->upsertPosts([['nodeId' => 'post-1']]));
            self::fail('Refused.');
        } catch (CloudFailure $failure) {
            self::assertSame(CloudFailure::AUTH, $failure->kind);
        }

        self::assertSame(
            ['at' => self::NOW, 'code' => 'http_403', 'cloudCode' => 'site_key_revoked'],
            $this->pause()->current()
        );
        $this->pause()->clear();
        self::assertFalse($this->pause()->isPaused());
        self::assertArrayNotHasKey(OptionNames::CLOUD_SYNC_PAUSED, $this->options->values);
    }

    public function testAMissingConnectionPausesTooWithoutACall(): void
    {
        $this->connected = false;

        try {
            $this->gate()->run(static fn (CloudSyncApi $api) => $api->upsertPosts([]));
            self::fail('Not connected.');
        } catch (CloudFailure $failure) {
            self::assertSame('not_connected', $failure->errorCode);
        }

        self::assertSame('not_connected', $this->pause()->current()['code'] ?? null);
        self::assertSame([], $this->cloud->requests);
    }

    public function testTooManyRequestsWaitsForRetryAfter(): void
    {
        $this->cloud->failWith(429, '{"success":false,"error":"Too many requests"}', ['Retry-After' => '120']);

        try {
            $this->gate()->run(static fn (CloudSyncApi $api) => $api->upsertPosts([['nodeId' => 'post-1']]));
            self::fail('Limited.');
        } catch (RetryLater $later) {
            self::assertSame(120000, $later->delayMs);
            $previous = $later->getPrevious();
            self::assertInstanceOf(CloudFailure::class, $previous);
            self::assertSame(CloudFailure::UNAVAILABLE, $previous->kind);
        }
        self::assertFalse($this->pause()->isPaused(), 'A limit is not a refused key.');
    }

    public function testOtherFailuresAreLeftToTheQueue(): void
    {
        $this->cloud->failWith(503, '{"message":"down"}');

        try {
            $this->gate()->run(static fn (CloudSyncApi $api) => $api->upsertPosts([['nodeId' => 'post-1']]));
            self::fail('Unavailable.');
        } catch (CloudFailure $failure) {
            self::assertSame('http_503', $failure->errorCode);
        }
        self::assertFalse($this->pause()->isPaused());
    }

    public function testASuspendedTenantIsRecordedAndTheJobWaitsWithoutPausingTheKey(): void
    {
        $this->cloud->suspended = true;

        try {
            $this->gate()->run(static fn (CloudSyncApi $api) => $api->upsertPosts([['nodeId' => 'post-1']]));
            self::fail('Suspended.');
        } catch (RetryLater $later) {
            self::assertSame(CloudSyncGate::SUSPENDED_WAIT_MS, $later->delayMs);
            $previous = $later->getPrevious();
            self::assertInstanceOf(CloudFailure::class, $previous);
            self::assertSame(CloudFailure::SUSPENDED, $previous->kind);
        }

        self::assertTrue($this->status()->tenantSuspended());
        self::assertFalse($this->pause()->isPaused(), 'The key is fine: not the pause of a refused key.');
        self::assertSame([], $this->cloud->nodes);
    }

    public function testThePublicThreadOfASuspendedTenantRecordsItToo(): void
    {
        $this->cloud->suspended = true;

        try {
            $this->gate()->run(static fn (CloudSyncApi $api) => $api->thread(str_repeat('a', 24), 1.5), false);
            self::fail('Suspended.');
        } catch (RetryLater $later) {
            $previous = $later->getPrevious();
            self::assertInstanceOf(CloudFailure::class, $previous);
            self::assertSame(CloudFailure::SUSPENDED, $previous->kind);
        }

        self::assertTrue($this->status()->tenantSuspended());
    }

    public function testAnAnswerOfASyncRouteRecordsTheTenantAsActiveAgain(): void
    {
        $this->status()->recordTenant(CloudStatus::TENANT_SUSPENDED, self::NOW - 3600);

        $this->gate()->run(static fn (CloudSyncApi $api) => $api->upsertPosts([['nodeId' => 'post-1']]));

        self::assertSame(['status' => 'active', 'at' => self::NOW], $this->status()->tenant());
    }

    public function testAReadOnlyTenantHoldsNothingAndASyncAnswerLeavesItReadOnly(): void
    {
        $this->cloud->readOnly = true;
        $this->status()->recordTenant(CloudStatus::TENANT_READ_ONLY, self::NOW - 3600);

        $this->gate()->run(static fn (CloudSyncApi $api) => $api->upsertPosts([['nodeId' => 'post-1']]));

        self::assertCount(1, $this->calls(), 'The sync routes stay open (contract v1 §7 item 18).');
        self::assertSame(
            ['status' => 'read_only', 'at' => self::NOW - 3600],
            $this->status()->tenant(),
            'Only whoami says the plan came back (D154).'
        );
        self::assertFalse($this->pause()->isPaused());
    }

    public function testARunThatCalledNothingLeavesTheTenantAsItWas(): void
    {
        $this->status()->recordTenant(CloudStatus::TENANT_SUSPENDED, self::NOW - 3600);

        $this->gate()->run(static function (): void {
        }, false);

        self::assertTrue($this->status()->tenantSuspended());
    }

    public function testAStatusJobSkipsAMalformedEntity(): void
    {
        $payload = ['entity' => 'not-an-entity', 'trash' => true];
        (new CloudPostStatusJob($this->gate()))->handle($payload, $this->deadline());

        self::assertSame([], $this->cloud->requests);
    }

    private function status(): CloudStatus
    {
        return new CloudStatus($this->options);
    }

    private function deadline(): Deadline
    {
        return Deadline::in(new FixedClock(0), 20000);
    }
}
