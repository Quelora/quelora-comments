<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Mode;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Admin\CloudLoginSetup;
use Quelora\Comments\Cloud\CloudConfigVersion;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\CloudModeSwitch;
use Quelora\Comments\Cloud\Connection\CloudConnection;
use Quelora\Comments\Cloud\Connection\CloudConnectionStore;
use Quelora\Comments\Cloud\Connection\CloudDevOverrides;
use Quelora\Comments\Cloud\Connection\SiteKey;
use Quelora\Comments\Cloud\Http\CloudClients;
use Quelora\Comments\Cloud\Http\CloudSigner;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Legal\CloudTermsRequired;
use Quelora\Comments\Cloud\Migration\CloudImportReport;
use Quelora\Comments\Cloud\Migration\CloudMigration;
use Quelora\Comments\Cloud\Migration\MigrationRefused;
use Quelora\Comments\Cloud\Migration\MigrationStore;
use Quelora\Comments\Cloud\Migration\UploadRecord;
use Quelora\Comments\Cloud\ModeSwitchFailure;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\FakeAdminSite;
use Quelora\Comments\Tests\Unit\Doubles\FakeMigrationExport;
use Quelora\Comments\Tests\Unit\Doubles\FakeMigrationUpload;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;
use Quelora\Comments\Tests\Unit\Doubles\FixedKeySource;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;
use Quelora\Comments\Tests\Unit\Doubles\TestTerms;

/**
 * The move to Quelora Cloud and back (stage 5.7, specs/cloud-mode.md §6.5) as a state machine, against the mock cloud
 * and a double of the export: each step, the pre-flight checklist with its blockers and warnings, the
 * acknowledgements, the refusals, and the way back.
 */
final class CloudMigrationTest extends TestCase
{
    private const NOW = 1800000000;

    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private InMemoryOptionStore $options;

    private MockCloud $cloud;

    private FakeAdminSite $site;

    private FixedClock $clock;

    /** The export double: what describe() answers. */
    private FakeMigrationExport $export;

    /** The upload's jobs. */
    private FakeMigrationUpload $upload;

    /** What the fingerprint answers. */
    private string $fingerprint = 'fingerprint-1';

    /** @var list<int> The times the fingerprint was asked for. */
    private array $fingerprints = [];

    private bool $development = false;

    private bool $oldPlugin = false;

    private int $backfills = 0;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
        TestTerms::accept($this->options);
        $this->options->values[OptionNames::CLIENT_ID] = MockCloud::CID;
        $this->cloud = (new MockCloud(self::NOW))->complete();
        $this->site = new FakeAdminSite();
        $this->clock = new FixedClock(self::NOW * 1000);
        $this->export = new FakeMigrationExport();
        $this->upload = new FakeMigrationUpload();
    }

    public function testAFreshSiteListsEveryBlockerWithoutACall(): void
    {
        $check = $this->migration()->switchToCloud();

        self::assertFalse($check['allowed']);
        self::assertSame(
            [
                MigrationRefused::NOT_MIGRATING,
                MigrationRefused::EXPORT_MISSING,
                ModeSwitchFailure::NOT_CONNECTED,
                ModeSwitchFailure::PRIVACY_UNAVAILABLE,
            ],
            $check['blockers']
        );
        self::assertSame([], $check['warnings']);
        self::assertSame([], $this->cloud->requests);
        self::assertSame([], $this->fingerprints, 'No table is read before there is a package.');
        $described = $this->migration()->describe();
        self::assertSame(CloudMigration::STEP_START, $described['step']);
        self::assertNull($described['migration']);
        self::assertSame(
            ['allowed' => false, 'blockers' => ['not_cloud'], 'warnings' => []],
            $described['switchToLocal']
        );
    }

    public function testTheWholeMoveThenTheWayBack(): void
    {
        $migration = $this->migration();
        $migration->start();
        self::assertSame(CloudMode::MIGRATING, $this->mode());
        self::assertSame(CloudMigration::STEP_EXPORT, $migration->describe()['step']);

        $migration->export();
        self::assertSame([self::NOW * 1000], $this->fingerprints, 'The fingerprint is taken before the export.');
        self::assertSame(1, $this->export->starts);
        self::assertSame(CloudMigration::RUNNING, $this->step($migration, CloudMigration::STEP_EXPORT));
        self::assertSame(
            CloudMigration::EXPORT_RUNNING,
            $this->checkOf($migration, 'export')['code']
        );

        $this->export->finish(self::SHA);
        self::assertSame(CloudMigration::STEP_CONNECT, $migration->describe()['step']);
        self::assertSame(CloudMigration::UPLOAD_NEEDED, $this->checkOf($migration, 'handover')['code']);

        $this->connect();
        self::assertSame(
            CloudMigration::CONNECTION_UNTESTED,
            $this->checkOf($migration, 'connection_test')['code']
        );
        $this->tested();
        self::assertSame(CloudMigration::STEP_UPLOAD, $migration->describe()['step']);
        self::assertSame([CloudMigration::UPLOAD_NEEDED], $migration->switchToCloud()['blockers']);

        $migration->upload(7);
        $state = (new MigrationStore($this->options))->load();
        self::assertNotNull($state);
        self::assertSame([$state->id], $this->upload->queued);
        self::assertSame(UploadRecord::RUNNING, $state->upload['status'] ?? null);
        self::assertSame(self::SHA, $state->upload['sha256']);
        self::assertSame(1234, $state->upload['size']);
        self::assertSame(CloudMigration::RUNNING, $this->step($migration, CloudMigration::STEP_UPLOAD));
        self::assertSame([CloudMigration::UPLOAD_RUNNING], $migration->switchToCloud()['blockers']);
        self::assertSame(
            MigrationRefused::UPLOAD_RUNNING,
            $this->refusal(fn () => $migration->upload(7))->reason,
            'One upload at a time.'
        );

        $this->uploaded();
        self::assertSame('done', $migration->describe()['upload']['status'] ?? null);
        self::assertSame(3, $migration->describe()['upload']['report']['collections']['comments']['inserted']);
        $check = $migration->switchToCloud();
        self::assertSame(['allowed' => true, 'blockers' => [], 'warnings' => []], $check);
        self::assertSame(CloudMigration::STEP_SWITCH, $migration->describe()['step']);

        self::assertSame([], $migration->toCloud([]));
        self::assertSame(CloudMode::CLOUD, $this->mode());
        self::assertSame(['GET /user/clients', 'PUT /client/update-cid'], $this->calls());
        self::assertSame(1, $this->backfills);
        $described = $migration->describe();
        self::assertNull($described['step']);
        self::assertSame(self::NOW * 1000, (new MigrationStore($this->options))->load()?->switchedAt);
        self::assertSame(
            ['allowed' => true, 'blockers' => [], 'warnings' => [CloudMigration::CLOUD_DATA_NOT_IMPORTED]],
            $described['switchToLocal']
        );

        // Back: the cloud's data is not imported (stage 5.8), which must be acknowledged.
        $this->cloud->requests = [];
        $refused = $this->refusal(fn () => $migration->toLocal([]));
        self::assertSame(MigrationRefused::ACKNOWLEDGEMENT_NEEDED, $refused->reason);
        self::assertSame([CloudMigration::CLOUD_DATA_NOT_IMPORTED], $refused->codes);
        self::assertSame(CloudMode::CLOUD, $this->mode());

        $this->clock->advance(5000);
        $migration->toLocal([CloudMigration::CLOUD_DATA_NOT_IMPORTED]);
        self::assertSame(CloudMode::LOCAL, $this->mode());
        self::assertSame([], $this->cloud->requests, 'Going back calls nothing.');
        self::assertSame(self::NOW * 1000 + 5000, (new MigrationStore($this->options))->load()?->returnedAt);
        self::assertSame(CloudMigration::STEP_START, $migration->describe()['step']);
    }

    public function testChangesSinceTheExportNeedAnAcknowledgement(): void
    {
        $migration = $this->readyToSwitch();
        $this->fingerprint = 'fingerprint-2';

        $check = $migration->switchToCloud();
        self::assertTrue($check['allowed']);
        self::assertSame([CloudMigration::EXPORT_OUTDATED], $check['warnings']);
        self::assertSame(
            [self::NOW * 1000],
            array_values(array_unique($this->fingerprints)),
            'Compared over the posts that existed at the export.'
        );

        $refused = $this->refusal(fn () => $migration->toCloud([]));
        self::assertSame(MigrationRefused::ACKNOWLEDGEMENT_NEEDED, $refused->reason);
        self::assertSame([CloudMigration::EXPORT_OUTDATED], $refused->codes);
        self::assertSame(CloudMode::MIGRATING, $this->mode());
        self::assertSame([], $this->cloud->requests);

        self::assertSame([CloudMigration::EXPORT_OUTDATED], $migration->toCloud([CloudMigration::EXPORT_OUTDATED]));
        self::assertSame(CloudMode::CLOUD, $this->mode());
    }

    public function testWithoutThePrivacyRoutesAProductionSiteIsBlockedAndADevelopmentSiteAcknowledges(): void
    {
        $migration = $this->readyToSwitch(false);

        $refused = $this->refusal(fn () => $migration->toCloud([ModeSwitchFailure::PRIVACY_UNAVAILABLE]));
        self::assertSame(MigrationRefused::BLOCKED, $refused->reason);
        self::assertSame([ModeSwitchFailure::PRIVACY_UNAVAILABLE], $refused->codes);

        $this->development = true;
        $migration = $this->migration();
        self::assertSame(
            ['allowed' => true, 'blockers' => [], 'warnings' => [ModeSwitchFailure::PRIVACY_UNAVAILABLE]],
            $migration->switchToCloud()
        );
        $refused = $this->refusal(fn () => $migration->toCloud([]));
        self::assertSame(MigrationRefused::ACKNOWLEDGEMENT_NEEDED, $refused->reason);
        self::assertSame(CloudMode::MIGRATING, $this->mode());
        $migration->toCloud([ModeSwitchFailure::PRIVACY_UNAVAILABLE]);
        self::assertSame(CloudMode::CLOUD, $this->mode());
    }

    public function testEachMissingStepBlocksTheSwitch(): void
    {
        $migration = $this->readyToSwitch();
        $this->oldPlugin = true;
        $migration = $this->migration();
        self::assertSame([CloudMigration::OLD_PLUGIN_ACTIVE], $migration->switchToCloud()['blockers']);
        $this->oldPlugin = false;

        // A connection without a site key, and a failed test.
        $this->connect(false);
        $this->tested(['whoami' => 'skip', 'config' => 'pass', 'cors' => 'pass', 'token' => 'fail']);
        self::assertSame(
            [CloudMigration::SITE_KEY_MISSING, CloudMigration::CONNECTION_TEST_FAILED],
            $this->migration()->switchToCloud()['blockers']
        );

        // A CORS failure alone is not one: the switch sets the site's origin.
        $this->connect();
        $this->tested(['whoami' => 'pass', 'config' => 'pass', 'cors' => 'fail', 'token' => 'pass']);
        self::assertSame(
            ['id' => 'connection_test', 'status' => 'pass', 'code' => CloudMigration::CORS_AT_SWITCH],
            $this->checkOf($this->migration(), 'connection_test')
        );

        // A new export forgets the hand-over and the upload.
        $this->migration()->export();
        $check = $this->migration()->switchToCloud();
        self::assertSame([CloudMigration::EXPORT_RUNNING], $check['blockers']);
        self::assertNull((new MigrationStore($this->options))->load()?->upload);
        $this->export->fail();
        self::assertSame([CloudMigration::EXPORT_FAILED], $this->migration()->switchToCloud()['blockers']);
        $this->export->finish(self::SHA);
        self::assertSame([CloudMigration::UPLOAD_NEEDED], $this->migration()->switchToCloud()['blockers']);

        // An export replaced by another one (a cancelled run and a new one): the migration's package is gone.
        $this->export->id = 'ffffffffffffffffffffffff';
        self::assertSame([MigrationRefused::EXPORT_MISSING], $this->migration()->switchToCloud()['blockers']);
    }

    public function testAHandedOverPackageStaysReadyAfterItsFileExpires(): void
    {
        $migration = $this->readyToSwitch();
        $this->export->idle();

        self::assertTrue($migration->switchToCloud()['allowed']);
    }

    public function testHowTheUploadEndedDecidesTheHandOverCheck(): void
    {
        $migration = $this->migration();
        $migration->start();
        $migration->export();
        $this->export->finish(self::SHA);
        $this->connect();
        $this->tested();
        $migration->upload(1);

        $this->upload->running = false;
        $this->upload->lastError = 'Gave up after 8 attempts.';
        self::assertSame([CloudMigration::UPLOAD_FAILED], $migration->switchToCloud()['blockers']);
        self::assertSame('stopped', $migration->describe()['upload']['status'] ?? null);
        self::assertSame('Gave up after 8 attempts.', $migration->describe()['upload']['error'] ?? null);
        self::assertSame(CloudMigration::FAILED, $this->step($migration, CloudMigration::STEP_UPLOAD));

        $cases = [
            [UploadRecord::FAILED, 'tenant_suspended', CloudMigration::UPLOAD_FAILED],
            [UploadRecord::REFUSED, 'cid_mismatch', CloudMigration::CLOUD_IMPORT_REFUSED],
            [UploadRecord::FAILED, 'import_crashed', CloudMigration::CLOUD_IMPORT_FAILED],
        ];
        foreach ($cases as [$status, $problem, $code]) {
            $this->ended($status, $problem, CloudMigration::CLOUD_IMPORT_FAILED === $code ? 'failed' : null);
            self::assertSame([$code], $migration->switchToCloud()['blockers'], $problem);
            self::assertSame($problem, $migration->describe()['upload']['problem']['code'] ?? null);
        }

        // Starting again sends what the cloud lacks: a new record, queued.
        $migration->upload(1);
        self::assertCount(2, $this->upload->queued);
        self::assertSame([CloudMigration::UPLOAD_RUNNING], $migration->switchToCloud()['blockers']);
    }

    public function testWhatTheCloudDidNotImportIsAWarningToAcknowledge(): void
    {
        $migration = $this->readyToSwitch();
        self::assertSame(
            ['id' => 'cloud_report', 'status' => CloudMigration::PASS, 'code' => null],
            $this->checkOf($migration, 'cloud_report')
        );
        $this->uploaded(['gamificationledgers', 'gamification/']);

        self::assertSame([CloudMigration::CLOUD_NOT_IMPORTED], $migration->switchToCloud()['warnings']);
        $refused = $this->refusal(fn () => $migration->toCloud([]));
        self::assertSame(MigrationRefused::ACKNOWLEDGEMENT_NEEDED, $refused->reason);
        self::assertSame([CloudMigration::CLOUD_NOT_IMPORTED], $refused->codes);

        $migration->toCloud([CloudMigration::CLOUD_NOT_IMPORTED]);
        self::assertSame(CloudMode::CLOUD, $this->mode());
    }

    public function testDocumentsTheCloudSkippedAreAWarningToAcknowledge(): void
    {
        $migration = $this->readyToSwitch();
        self::assertSame(
            ['id' => 'cloud_skipped', 'status' => CloudMigration::PASS, 'code' => null],
            $this->checkOf($migration, 'cloud_skipped')
        );
        $this->uploaded([], 4000);

        self::assertSame([CloudMigration::CLOUD_SKIPPED], $migration->switchToCloud()['warnings']);
        self::assertSame([], $migration->switchToCloud()['blockers']);
        $refused = $this->refusal(fn () => $migration->toCloud([]));
        self::assertSame(MigrationRefused::ACKNOWLEDGEMENT_NEEDED, $refused->reason);
        self::assertSame([CloudMigration::CLOUD_SKIPPED], $refused->codes);

        $report = $migration->describe()['migration']['handover']['report'];
        $skipped = CloudImportReport::skipped($report);
        self::assertSame(
            [
                'total' => 4000,
                'collections' => ['comments' => 4000],
                'reasons' => ['duplicate_key' => 2, 'not_in_tenant' => 1],
            ],
            $skipped
        );
        self::assertSame(
            "comments 4000 (reasons in the cloud's sample: duplicate_key 2, not_in_tenant 1)",
            CloudImportReport::skippedText($skipped)
        );

        $migration->toCloud([CloudMigration::CLOUD_SKIPPED]);
        self::assertSame(CloudMode::CLOUD, $this->mode());
    }

    public function testTheManualHandOverIsLeftOnlyToDevelopmentSites(): void
    {
        $migration = $this->migration();
        $migration->start();
        $migration->export();
        $this->export->finish(self::SHA);
        self::assertSame(
            MigrationRefused::DEVELOPMENT_ONLY,
            $this->refusal(fn () => $migration->handOver(self::SHA, 1))->reason
        );

        $this->development = true;
        $migration = $this->migration();
        self::assertSame(
            MigrationRefused::PACKAGE_MISMATCH,
            $this->refusal(fn () => $migration->handOver(str_repeat('b', 64), 1))->reason
        );
        $migration->handOver(strtoupper(self::SHA), 7);
        $state = (new MigrationStore($this->options))->load();
        self::assertSame(7, $state?->handover['by'] ?? null);
        self::assertSame(self::SHA, $state->handover['sha256']);
        self::assertNull($state->handover['importId']);
        self::assertSame(CloudMigration::PASS, $this->checkOf($migration, 'handover')['status']);
    }

    public function testRefusals(): void
    {
        $migration = $this->migration();
        self::assertSame(MigrationRefused::NOT_MIGRATING, $this->refusal(fn () => $migration->export())->reason);
        self::assertSame(MigrationRefused::NOT_MIGRATING, $this->refusal(fn () => $migration->upload(1))->reason);
        self::assertSame(MigrationRefused::NOT_MIGRATING, $this->refusal(fn () => $migration->cancel())->reason);
        self::assertSame(MigrationRefused::NOT_CLOUD, $this->refusal(fn () => $migration->toLocal([]))->reason);
        self::assertSame(0, $this->export->starts);

        $migration->start();
        self::assertSame(MigrationRefused::NOT_LOCAL, $this->refusal(fn () => $migration->start())->reason);
        self::assertSame(MigrationRefused::EXPORT_MISSING, $this->refusal(fn () => $migration->upload(1))->reason);
        $migration->export();
        self::assertSame(
            MigrationRefused::EXPORT_MISSING,
            $this->refusal(fn () => $migration->upload(1))->reason,
            'Not before the package is ready.'
        );
        $this->export->finish(self::SHA);
        self::assertSame(MigrationRefused::NOT_CONNECTED, $this->refusal(fn () => $migration->upload(1))->reason);
        $this->connect(false);
        self::assertSame(MigrationRefused::SITE_KEY_MISSING, $this->refusal(fn () => $migration->upload(1))->reason);
        $this->connect();
        $this->upload = new FakeMigrationUpload();
        $this->upload->running = true;
        self::assertSame(
            MigrationRefused::UPLOAD_RUNNING,
            $this->refusal(fn () => $this->migration()->upload(1))->reason
        );
        self::assertSame([], $this->upload->queued);
        self::assertSame(
            MigrationRefused::UPLOAD_UNAVAILABLE,
            $this->refusal(fn () => $this->migration(false)->upload(1))->reason,
            'A site without the job queue cannot upload.'
        );
        self::assertSame(MigrationRefused::NOT_CLOUD, $this->refusal(fn () => $migration->toLocal([]))->reason);

        $this->export->refuse = true;
        $this->expectException(\Quelora\Comments\Cloud\Export\ExportRefused::class);
        $migration->export();
    }

    public function testEveryStepTowardsTheCloudNeedsTheAcceptedTerms(): void
    {
        unset($this->options->values[OptionNames::CLOUD_TERMS]);
        $migration = $this->migration();
        self::assertSame(
            ['id' => 'terms', 'status' => CloudMigration::FAIL, 'code' => CloudTermsRequired::CODE],
            $this->checkOf($migration, 'terms')
        );
        self::assertSame(CloudTermsRequired::CODE, $migration->switchToCloud()['blockers'][0]);
        $this->assertTermsRequired(fn () => $migration->start());
        self::assertSame(CloudMode::LOCAL, $this->mode());

        // Accepted, the move gets ready; then a newer version of the terms holds every step that sends or hands over.
        TestTerms::accept($this->options);
        self::assertSame(CloudMigration::PASS, $this->checkOf($migration, 'terms')['status']);
        $ready = $this->readyToSwitch();
        $this->options->values[OptionNames::CLOUD_TERMS]['termsVersion'] = '2000-01-01';
        $this->cloud->requests = [];
        $this->assertTermsRequired(fn () => $ready->export());
        $this->assertTermsRequired(fn () => $ready->upload(1));
        $this->assertTermsRequired(fn () => $ready->toCloud([]));
        self::assertSame(1, $this->export->starts, 'Only the export made before.');
        self::assertSame([], $this->cloud->requests);
        self::assertSame(CloudMode::MIGRATING, $this->mode());
        self::assertSame(0, $this->backfills);

        // Cancelling never needs them.
        $ready->cancel();
        self::assertSame(CloudMode::LOCAL, $this->mode());
    }

    public function testCancellingGoesBackToLocalModeAndForgetsTheMigration(): void
    {
        $migration = $this->migration();
        $migration->start();
        $migration->export();

        $migration->cancel();

        self::assertSame(CloudMode::LOCAL, $this->mode());
        self::assertNull((new MigrationStore($this->options))->load());
        self::assertSame([], $this->cloud->requests);
    }

    public function testACloudThatRefusesTheLoginValuesLeavesTheSiteMigrating(): void
    {
        $migration = $this->readyToSwitch();
        $this->cloud->failWith(403, '{"success":false,"code":"site_key_scope","message":"Wrong client"}');

        try {
            $migration->toCloud([]);
            self::fail('The switch fails.');
        } catch (ModeSwitchFailure $failure) {
            self::assertSame(ModeSwitchFailure::CLOUD_SETTINGS, $failure->reason);
        }
        self::assertSame(CloudMode::MIGRATING, $this->mode());
        self::assertNull((new MigrationStore($this->options))->load()?->switchedAt);
        self::assertSame(0, $this->backfills);
    }

    /**
     * A migration with its package handed over, connected and tested: nothing blocks the switch.
     */
    private function readyToSwitch(bool $privacy = true): CloudMigration
    {
        $migration = $this->migration();
        $migration->start();
        $migration->export();
        $this->export->finish(self::SHA);
        $this->connect(true, $privacy);
        $this->tested();
        $migration->upload(1);
        $this->uploaded();

        return $migration;
    }

    /**
     * Ends the upload with a problem, as PackageUploader does.
     */
    private function ended(string $status, string $problem, ?string $cloud): void
    {
        $store = new MigrationStore($this->options);
        $state = $store->load();
        self::assertNotNull($state);
        $upload = (array) $state->upload;
        $upload['status'] = $status;
        $upload['problem'] = ['code' => $problem, 'message' => ''];
        $upload['cloud'] = null === $cloud ? null : ['status' => $cloud, 'progress' => null, 'duplicate' => false];
        $state->upload = $upload;
        $store->save($state);
        $this->upload->running = false;
    }

    private function assertTermsRequired(callable $action): void
    {
        try {
            $action();
            self::fail('The terms are not accepted.');
        } catch (CloudTermsRequired $required) {
            self::assertSame(CloudTermsRequired::CODE, $required->getMessage());
        }
    }

    private function mode(): string
    {
        return (new CloudMode($this->options))->current();
    }

    private function refusal(callable $action): MigrationRefused
    {
        try {
            $action();
        } catch (MigrationRefused $refused) {
            return $refused;
        }
        self::fail('The action is refused.');
    }

    /**
     * @return array{id: string, status: string, code: string|null}
     */
    private function checkOf(CloudMigration $migration, string $id): array
    {
        foreach ($migration->checks() as $check) {
            if ($id === $check['id']) {
                return $check;
            }
        }
        self::fail('No check ' . $id);
    }

    private function step(CloudMigration $migration, string $id): string
    {
        foreach ($migration->describe()['steps'] as $step) {
            if ($id === $step['id']) {
                return $step['status'];
            }
        }
        self::fail('No step ' . $id);
    }

    private function connect(bool $withKey = true, bool $privacy = true): void
    {
        (new CloudStatus($this->options))->recordIntegration(['privacy' => $privacy], '1');
        (new CloudStatus($this->options))->forgetTest();
        $this->store()->save(new CloudConnection(
            MockCloud::CID,
            MockCloud::DASHBOARD,
            MockCloud::PUBLIC_API,
            $withKey ? new SiteKey(MockCloud::KEY_ID, Secret::of(MockCloud::KEY_SECRET)) : null,
            Secret::of(MockCloud::WIDGET_SECRET)
        ));
    }

    /**
     * Records a connection test.
     *
     * @param array<string, string> $steps Each step's status.
     */
    private function tested(array $steps = []): void
    {
        $steps = [] === $steps
            ? ['whoami' => 'pass', 'config' => 'pass', 'cors' => 'pass', 'token' => 'pass']
            : $steps;
        $list = [];
        foreach ($steps as $id => $status) {
            $list[] = ['id' => $id, 'status' => $status, 'code' => $status];
        }
        (new CloudStatus($this->options))->recordTest(
            ['success' => !in_array('fail', $steps, true), 'complete' => false, 'steps' => $list],
            self::NOW
        );
    }

    private function migration(bool $withUpload = true): CloudMigration
    {
        $dev = new CloudDevOverrides($this->options, static fn (): string => 'production');
        $status = new CloudStatus($this->options);
        $switch = new CloudModeSwitch(
            $this->options,
            $this->store(),
            new CloudClients(
                $this->cloud,
                new CloudSigner(static fn (): int => self::NOW, static fn (): string => 'https://site.example.test'),
                $status,
                $dev,
                static fn (): float => (float) self::NOW
            ),
            new ClientId($this->options),
            new CloudLoginSetup($this->site),
            new CloudConfigVersion($this->options),
            $status,
            TestTerms::of($this->options),
            fn (): bool => $this->development,
            function (): void {
                ++$this->backfills;
            }
        );

        return new CloudMigration(
            new CloudMode($this->options),
            $this->options,
            new MigrationStore($this->options),
            $switch,
            $this->store(),
            new ClientId($this->options),
            $status,
            TestTerms::of($this->options),
            $this->export,
            function (int $since): string {
                $this->fingerprints[] = $since;

                return $this->fingerprint;
            },
            fn (): bool => $this->development,
            fn (): bool => $this->oldPlugin,
            new ObjectIdGenerator(static fn (): int => self::NOW, "\x01\x02\x03\x04\x05", 1),
            $this->clock,
            null,
            $withUpload ? $this->upload : null
        );
    }

    /**
     * Ends the upload as PackageUploader does once the cloud's import is done: the record and the hand-over.
     */
    /**
     * @param list<string> $notImported What the cloud did not import.
     */
    private function uploaded(array $notImported = [], int $skipped = 0): void
    {
        $store = new MigrationStore($this->options);
        $state = $store->load();
        self::assertNotNull($state);
        $upload = (array) $state->upload;
        $report = [
            'collections' => [
                'comments' => [
                    'inserted' => 3,
                    'updated' => 0,
                    'unchanged' => 0,
                    'removed' => 0,
                    'skipped' => $skipped,
                ],
                'profilelikes' => ['inserted' => 1, 'updated' => 0, 'unchanged' => 0, 'removed' => 0, 'skipped' => 0],
            ],
            'skipped' => array_map(
                static fn (int $line): array => [
                    'collection' => 'comments',
                    'id' => sprintf('%024x', $line),
                    'reason' => 1 === $line ? 'not_in_tenant' : 'duplicate_key',
                    'line' => $line,
                ],
                $skipped > 0 ? range(1, min($skipped, 3)) : []
            ),
            'notImported' => $notImported,
            'warnings' => [],
        ];
        $upload['status'] = UploadRecord::DONE;
        $upload['importId'] = 'eeeeeeeeeeeeeeeeeeeeeeee';
        $upload['received'] = $upload['size'];
        $upload['report'] = $report;
        $state->upload = $upload;
        $state->handover = [
            'at' => $this->clock->milliseconds(),
            'by' => (int) $upload['by'],
            'file' => (string) $upload['file'],
            'size' => (int) $upload['size'],
            'sha256' => (string) $upload['sha256'],
            'importId' => 'eeeeeeeeeeeeeeeeeeeeeeee',
            'report' => $report,
        ];
        $store->save($state);
        $this->upload->running = false;
    }

    private function store(): CloudConnectionStore
    {
        return new CloudConnectionStore(
            $this->options,
            new SecretCipher(FixedKeySource::vectorKey()),
            new CloudDevOverrides($this->options, static fn (): string => 'production')
        );
    }

    /**
     * @return list<string>
     */
    private function calls(): array
    {
        return array_map(
            static fn (array $request): string => $request['method'] . ' '
                . (string) parse_url($request['url'], PHP_URL_PATH),
            $this->cloud->requests
        );
    }
}
