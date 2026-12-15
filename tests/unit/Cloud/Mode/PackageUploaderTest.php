<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Mode;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Connection\CloudConnection;
use Quelora\Comments\Cloud\Connection\CloudDevOverrides;
use Quelora\Comments\Cloud\Connection\SiteKey;
use Quelora\Comments\Cloud\Http\CloudClient;
use Quelora\Comments\Cloud\Http\CloudClients;
use Quelora\Comments\Cloud\Http\CloudSigner;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Migration\MigrationState;
use Quelora\Comments\Cloud\Migration\MigrationStore;
use Quelora\Comments\Cloud\Migration\PackageUploader;
use Quelora\Comments\Cloud\Migration\UploadRecord;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\RetryLater;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;

/**
 * The upload of the migration's package to the cloud (specs/cloud-mode.md §6.5 step 4) against the mock cloud's
 * migration routes: slices from what the cloud received, resumption after a lost answer or a new start without
 * sending anything twice, the hand-over once the cloud's import is done, and each refusal as the upload's problem.
 */
final class PackageUploaderTest extends TestCase
{
    private const NOW = 1800000000;

    private const MIGRATION = 'cccccccccccccccccccccccc';

    private const EXPORT = 'dddddddddddddddddddddddd';

    private const BASE = '/client/' . MockCloud::CID . '/migration/imports';

    private InMemoryOptionStore $options;

    private MockCloud $cloud;

    private FixedClock $clock;

    private string $path;

    private string $package;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
        $this->options->values[OptionNames::MODE] = CloudMode::MIGRATING;
        $this->cloud = (new MockCloud(self::NOW))->complete();
        $this->clock = new FixedClock(self::NOW * 1000);
        $this->path = (string) tempnam(sys_get_temp_dir(), 'qc-upload-');
        $this->package = random_bytes(45);
        file_put_contents($this->path, $this->package);
        $this->begin();
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testSendsThePackageInSlicesThenFollowsTheImportToTheHandOver(): void
    {
        self::assertSame(0, $this->advance(), 'Four slices per job; the fifth waits for the next one.');
        self::assertSame(
            ['POST ' . self::BASE, 'PUT chunk 0', 'PUT chunk 10', 'PUT chunk 20', 'PUT chunk 30'],
            $this->calls()
        );
        self::assertSame(40, $this->upload()['received']);

        $this->cloud->requests = [];
        self::assertSame(PackageUploader::FOLLOW_DELAY_MS, $this->advance());
        self::assertSame(['PUT chunk 40', 'POST complete', 'GET import'], $this->calls());
        self::assertSame(UploadRecord::PHASE_FOLLOW, $this->upload()['phase']);
        self::assertSame('importing', $this->upload()['cloud']['status']);
        self::assertSame('comments', $this->upload()['cloud']['progress']['collection']);

        self::assertNull($this->advance());
        $upload = $this->upload();
        self::assertSame(UploadRecord::DONE, $upload['status']);
        self::assertNull($upload['problem']);
        self::assertSame(3, $upload['report']['collections']['comments']['inserted']);
        self::assertSame(['gamificationledgers'], $upload['report']['notImported']);
        $handover = $this->state()->handover;
        self::assertNotNull($handover);
        self::assertSame(hash('sha256', $this->package), $handover['sha256']);
        self::assertSame(45, $handover['size']);
        self::assertSame($upload['importId'], $handover['importId']);
        self::assertSame(7, $handover['by']);
        self::assertSame('done', $this->cloud->migration->import((string) $upload['importId'])['status']);
    }

    public function testALostAnswerSendsTheSliceAgainWithoutDuplicatingIt(): void
    {
        $this->cloud->migration->lostAnswers = 1;
        try {
            $this->advance();
            self::fail('The job tries again later.');
        } catch (RetryLater) {
            // The cloud wrote the slice; the plugin did not hear it.
        }
        self::assertSame(0, $this->upload()['received']);
        self::assertSame(UploadRecord::RUNNING, $this->upload()['status']);

        $this->finish();

        self::assertSame(2, count(array_filter($this->calls(), static fn (string $c): bool => 'PUT chunk 0' === $c)));
        self::assertSame(UploadRecord::DONE, $this->upload()['status'], 'The cloud holds the package exactly once.');
    }

    public function testANewStartGoesOnFromWhatTheCloudReceived(): void
    {
        $this->advance();
        self::assertSame(40, $this->upload()['received']);

        $this->begin();
        $this->cloud->requests = [];
        $this->finish();

        self::assertSame(['POST ' . self::BASE, 'PUT chunk 40', 'POST complete'], array_slice($this->calls(), 0, 3));
        self::assertSame(UploadRecord::DONE, $this->upload()['status']);
    }

    public function testAGapTheCloudReportsResumesFromWhatItHolds(): void
    {
        $this->advance();
        $this->cloud->migration->forget((string) $this->upload()['importId'], 25);
        $this->cloud->requests = [];

        $this->finish();

        self::assertSame(['PUT chunk 40', 'PUT chunk 25', 'PUT chunk 35'], array_slice($this->calls(), 0, 3));
        self::assertSame(UploadRecord::DONE, $this->upload()['status']);
    }

    public function testAnImportTheCloudNoLongerHasIsOpenedAgain(): void
    {
        $this->advance();
        $lost = (string) $this->upload()['importId'];
        unset($this->cloud->migration->imports[$lost]);
        $this->cloud->requests = [];

        $this->finish();

        self::assertSame(['PUT chunk 40', 'POST ' . self::BASE, 'PUT chunk 0'], array_slice($this->calls(), 0, 3));
        self::assertNotSame($lost, $this->upload()['importId']);
        self::assertSame(UploadRecord::DONE, $this->upload()['status']);
    }

    public function testAPackageTheCloudImportedAlreadyIsNotSentAgain(): void
    {
        $this->finish();
        $first = $this->upload()['importId'];
        $this->begin();
        $this->cloud->requests = [];

        self::assertNull($this->advance());

        self::assertSame(['POST ' . self::BASE], $this->calls());
        $upload = $this->upload();
        self::assertSame(UploadRecord::DONE, $upload['status']);
        self::assertTrue($upload['cloud']['duplicate']);
        self::assertSame($first, $this->state()->handover['importId'] ?? null);
    }

    public function testAnAbandonedUploadOfAnotherPackageIsCancelledOnlyWhenAsked(): void
    {
        $this->advance();
        $abandoned = (string) $this->upload()['importId'];
        $this->package = random_bytes(30);
        file_put_contents($this->path, $this->package);
        $this->begin();
        $this->cloud->requests = [];

        self::assertNull($this->advance());
        self::assertSame(['POST ' . self::BASE], $this->calls(), 'The 409 carries the import that holds the tenant.');
        $upload = $this->upload();
        self::assertSame(UploadRecord::FAILED, $upload['status']);
        self::assertSame('import_running', $upload['problem']['code']);
        self::assertSame(
            ['id' => $abandoned, 'status' => 'receiving', 'size' => 45, 'received' => 40,
                'updatedAt' => '2027-01-15T08:00:00.000Z'],
            $upload['blocking']
        );
        self::assertSame('receiving', $this->cloud->migration->import($abandoned)['status']);

        $this->begin(null, 'bbbbbbbbbbbbbbbbbbbbbbbb');
        self::assertNull($this->advance());
        self::assertSame('receiving', $this->cloud->migration->import($abandoned)['status'], 'Another id: kept.');

        $this->begin(null, $abandoned);
        $this->cloud->requests = [];
        self::assertSame(0, $this->advance());
        self::assertSame(['POST ' . self::BASE, 'DELETE import'], $this->calls());
        self::assertSame('cancelled', $this->cloud->migration->import($abandoned)['status']);

        $this->finish();
        self::assertSame(UploadRecord::DONE, $this->upload()['status']);
    }

    public function testAnotherPackageTheCloudImportsIsWaitedFor(): void
    {
        $this->cloud->migration->polls = 5;
        $this->finish(2);
        $this->package = random_bytes(30);
        file_put_contents($this->path, $this->package);
        $this->begin();

        self::assertSame(PackageUploader::BUSY_DELAY_MS, $this->advance());
        self::assertSame(UploadRecord::RUNNING, $this->upload()['status']);
        self::assertNull($this->upload()['importId']);
    }

    public function testAPackageThatDiffersFromItsRecordIsRefusedByTheCloud(): void
    {
        $this->begin(str_repeat('e', 64));

        $this->finish();

        $upload = $this->upload();
        self::assertSame(UploadRecord::FAILED, $upload['status']);
        self::assertSame('checksum', $upload['problem']['code']);
        self::assertSame('refused', $this->cloud->migration->import((string) $upload['importId'])['status']);
        self::assertNull($this->state()->handover);
    }

    /**
     * @dataProvider refusals
     */
    public function testARefusalStopsTheUploadWithTheCloudsCode(callable $setUp, string $status, string $code): void
    {
        $setUp($this->cloud);

        $this->finish();

        $upload = $this->upload();
        self::assertSame($status, $upload['status']);
        self::assertSame($code, $upload['problem']['code']);
        self::assertNull($this->state()->handover);
    }

    /**
     * @return array<string, array{0: callable(MockCloud): void, 1: string, 2: string}>
     */
    public static function refusals(): array
    {
        return [
            'suspended' => [static function (MockCloud $cloud): void {
                $cloud->suspended = true;
            }, UploadRecord::FAILED, 'tenant_suspended'],
            'read-only' => [static function (MockCloud $cloud): void {
                $cloud->readOnly = true;
            }, UploadRecord::FAILED, 'tenant_read_only'],
            'too large' => [static function (MockCloud $cloud): void {
                $cloud->migration->maxSize = 10;
            }, UploadRecord::FAILED, 'too_large'],
            'no tenant' => [static function (MockCloud $cloud): void {
                $cloud->migration->tenant = false;
            }, UploadRecord::FAILED, 'tenant_not_found'],
            'no routes' => [static function (MockCloud $cloud): void {
                $cloud->migration->routes = false;
            }, UploadRecord::FAILED, 'migration_unavailable'],
            'revoked key' => [static function (MockCloud $cloud): void {
                $cloud->revokeKey();
            }, UploadRecord::FAILED, 'site_key_revoked'],
            'import refused' => [static function (MockCloud $cloud): void {
                $cloud->migration->outcome = 'refused';
                $cloud->migration->problem = ['code' => 'cid_mismatch', 'message' => 'Another site.'];
            }, UploadRecord::REFUSED, 'cid_mismatch'],
            'import failed' => [static function (MockCloud $cloud): void {
                $cloud->migration->outcome = 'failed';
                $cloud->migration->problem = ['code' => 'import_crashed', 'message' => 'Crashed.'];
            }, UploadRecord::FAILED, 'import_crashed'],
        ];
    }

    public function testAFailedCloudImportKeepsTheCloudsStatus(): void
    {
        $this->cloud->migration->outcome = 'failed';

        $this->finish();

        self::assertSame('failed', $this->upload()['cloud']['status']);
    }

    public function testACloudThatDoesNotAnswerIsTriedAgainLater(): void
    {
        $this->cloud->unreachable();

        $this->expectException(RetryLater::class);
        try {
            $this->advance();
        } finally {
            self::assertSame(UploadRecord::RUNNING, $this->upload()['status']);
            self::assertSame(UploadRecord::PHASE_OPEN, $this->upload()['phase']);
        }
    }

    public function testAnUploadOutsideItsMigrationStops(): void
    {
        $this->options->values[OptionNames::MODE] = CloudMode::LOCAL;

        self::assertNull($this->advance());

        self::assertSame(UploadRecord::FAILED, $this->upload()['status']);
        self::assertSame('not_migrating', $this->upload()['problem']['code']);
        self::assertSame([], $this->cloud->requests);
    }

    public function testAMissingPackageStops(): void
    {
        unlink($this->path);

        self::assertNull($this->advance());

        self::assertSame('export_missing', $this->upload()['problem']['code']);
        self::assertSame([], $this->cloud->requests);
    }

    /**
     * Starts the upload as CloudMigration::upload() does: a new record of the package.
     */
    private function begin(?string $sha256 = null, ?string $cancel = null): void
    {
        $state = (new MigrationStore($this->options))->load()
            ?? new MigrationState(self::MIGRATION, self::NOW * 1000, self::EXPORT);
        $state->upload = UploadRecord::start(
            self::EXPORT,
            'quelora-export.zip',
            strlen($this->package),
            $sha256 ?? hash('sha256', $this->package),
            7,
            $this->clock->milliseconds(),
            $cancel
        );
        $state->handover = null;
        (new MigrationStore($this->options))->save($state);
    }

    /**
     * Runs jobs until the upload stops asking for one (as the queue would), or `$jobs` ran.
     */
    private function finish(int $jobs = 20): void
    {
        for ($i = 0; $i < $jobs; ++$i) {
            try {
                if (null === $this->advance()) {
                    return;
                }
            } catch (RetryLater) {
                // The next attempt.
            }
        }
    }

    private function advance(): ?int
    {
        return $this->uploader()->advance(self::MIGRATION, Deadline::in($this->clock, 20000));
    }

    /**
     * @return array<string, mixed>
     */
    private function upload(): array
    {
        return (array) $this->state()->upload;
    }

    private function state(): MigrationState
    {
        $state = (new MigrationStore($this->options))->load();
        self::assertNotNull($state);

        return $state;
    }

    private function uploader(): PackageUploader
    {
        $clients = new CloudClients(
            $this->cloud,
            new CloudSigner(static fn (): int => self::NOW, static fn (): string => 'https://site.example.test'),
            new CloudStatus($this->options),
            new CloudDevOverrides($this->options, static fn (): string => 'production'),
            static fn (): float => (float) self::NOW
        );
        $client = $clients->of(new CloudConnection(
            MockCloud::CID,
            MockCloud::DASHBOARD,
            MockCloud::PUBLIC_API,
            new SiteKey(MockCloud::KEY_ID, Secret::of(MockCloud::KEY_SECRET)),
            Secret::of(MockCloud::WIDGET_SECRET)
        ));

        return new PackageUploader(
            new MigrationStore($this->options),
            new CloudMode($this->options),
            static fn (): CloudClient => $client,
            fn (): string => $this->path,
            $this->clock,
            10,
            PackageUploader::FOLLOW_DELAY_MS
        );
    }

    /**
     * The calls to the migration routes, short: `PUT chunk <offset>`, `GET import`, `POST complete`, …
     *
     * @return list<string>
     */
    private function calls(): array
    {
        return array_map(static function (array $request): string {
            $path = (string) parse_url($request['url'], PHP_URL_PATH);
            parse_str((string) parse_url($request['url'], PHP_URL_QUERY), $query);
            if (str_ends_with($path, '/chunk')) {
                return 'PUT chunk ' . (string) ($query['offset'] ?? '');
            }
            if (str_ends_with($path, '/complete')) {
                return 'POST complete';
            }
            if (1 === preg_match('#/imports/[0-9a-f]{24}$#', $path)) {
                return $request['method'] . ' import';
            }

            return $request['method'] . ' ' . $path;
        }, $this->cloud->requests);
    }
}
