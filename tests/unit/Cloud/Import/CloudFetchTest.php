<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Import;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Connection\CloudConnection;
use Quelora\Comments\Cloud\Connection\CloudDevOverrides;
use Quelora\Comments\Cloud\Connection\SiteKey;
use Quelora\Comments\Cloud\Export\ExportStorage;
use Quelora\Comments\Cloud\Http\CloudClient;
use Quelora\Comments\Cloud\Http\CloudClients;
use Quelora\Comments\Cloud\Http\CloudSigner;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Import\CloudFetch;
use Quelora\Comments\Cloud\Import\ImportRefused;
use Quelora\Comments\Cloud\Import\ImportRun;
use Quelora\Comments\Cloud\Import\ImportRunStore;
use Quelora\Comments\Cloud\Import\ImportSteps;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\RetryLater;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;

/**
 * Bringing the data back from the cloud (specs/cloud-mode.md §6.5, the way back): the cloud's export followed, its
 * package downloaded in `Range` slices into the import folder, resumed from the bytes the site holds, and checked
 * against the export's SHA-256 before the import's check runs.
 */
final class CloudFetchTest extends TestCase
{
    private const NOW = 1800000000;

    private const RUN = 'ffffffffffffffffffffffff';

    private const DIRECTORY = '0123456789abcdef0123456789abcdef';

    private const EXPORTS = '/client/' . MockCloud::CID . '/migration/exports';

    private InMemoryOptionStore $options;

    private MockCloud $cloud;

    private FixedClock $clock;

    private string $base;

    private int $checks = 0;

    /** @var list<string> */
    private array $queued = [];

    private bool $jobRunning = false;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
        $this->options->values[OptionNames::MODE] = CloudMode::CLOUD;
        $this->cloud = (new MockCloud(self::NOW))->complete();
        $this->cloud->migration->package = random_bytes(45);
        $this->cloud->migration->exportPolls = 0;
        $this->clock = new FixedClock(self::NOW * 1000);
        $this->base = sys_get_temp_dir() . '/qc-fetch-' . bin2hex(random_bytes(6));
        mkdir($this->base . '/' . self::DIRECTORY, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->base . '/*/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->base . '/*') ?: [] as $folder) {
            rmdir($folder);
        }
        @rmdir($this->base);
    }

    public function testFollowsTheExportThenDownloadsThePackageInRangeSlices(): void
    {
        $this->fetch()->start(3);
        self::assertSame([self::RUN], $this->queued);

        self::assertSame(CloudFetch::FOLLOW_DELAY_MS, $this->advance(), 'The cloud makes its export.');
        self::assertSame(0, $this->advance(), 'Eight slices per job.');
        self::assertSame(['POST ' . self::EXPORTS, 'GET export', 'GET 0-4', 'GET 5-9', 'GET 10-14', 'GET 15-19',
            'GET 20-24', 'GET 25-29', 'GET 30-34', 'GET 35-39'], $this->calls());
        self::assertSame(40, $this->current()->received);
        self::assertSame(0, $this->checks);

        self::assertNull($this->advance());
        $run = $this->current();
        self::assertSame(ImportRun::UPLOADING, $run->status, 'Handed to the import, which checks it.');
        self::assertSame(1, $this->checks);
        self::assertSame(45, $run->size);
        self::assertSame('done', $run->fetch['phase'] ?? null);
        self::assertSame(hash('sha256', $this->cloud->migration->package), $run->fetch['sha256'] ?? null);
        self::assertSame($this->cloud->migration->package, (string) file_get_contents($this->file()));
        self::assertMatchesRegularExpression('/^quelora-cloud-qu-mockcld1-test1-\d{8}-\d{6}\.zip$/', $run->file);
    }

    public function testALostSliceIsFetchedAgainFromTheBytesTheSiteHolds(): void
    {
        $this->fetch()->start(3);
        $this->advance();
        $this->advance();
        $this->cloud->unreachable();
        try {
            $this->advance();
            self::fail('The job tries again later.');
        } catch (RetryLater) {
            // The cloud does not answer.
        }
        self::assertSame(40, $this->current()->received);

        $this->cloud = $this->cloudLike($this->cloud);
        $this->cloud->requests = [];
        self::assertNull($this->advance());

        self::assertSame(['GET 40-44'], $this->calls());
        self::assertSame($this->cloud->migration->package, (string) file_get_contents($this->file()));
        self::assertSame(1, $this->checks);
    }

    public function testAPackageThatDoesNotMatchItsSha256IsDiscarded(): void
    {
        $this->cloud->migration->corrupt = true;
        $this->fetch()->start(3);

        $this->finish();

        $run = $this->current();
        self::assertSame(ImportRun::REFUSED, $run->status);
        self::assertSame('checksum', $run->problem['code'] ?? null);
        self::assertFileDoesNotExist($this->file());
        self::assertSame(0, $this->checks);
    }

    public function testAnotherPackageThanTheExportsStops(): void
    {
        $this->fetch()->start(3);
        $this->advance();
        $this->advance();
        $this->cloud->migration->package = random_bytes(45);

        self::assertNull($this->advance());

        self::assertSame('package_changed', $this->current()->fetch['problem']['code'] ?? null);
        self::assertSame(ImportRun::FETCHING, $this->current()->status);
    }

    public function testAServerThatIgnoresRangeIsTakenOnlyForTheWholePackageFromItsStart(): void
    {
        $this->cloud->migration->ignoreRange = true;
        $this->fetch()->start(3);

        $this->finish();

        self::assertSame(ImportRun::UPLOADING, $this->current()->status);
        self::assertSame(1, $this->checks);
    }

    public function testAnAnswerThatIsNotTheSliceAskedForStops(): void
    {
        $this->fetch()->start(3);
        $this->advance();
        $this->advance();
        $this->cloud->migration->ignoreRange = true;

        self::assertNull($this->advance());

        self::assertSame('unexpected_answer', $this->current()->fetch['problem']['code'] ?? null);
        self::assertSame(40, $this->current()->received);
        self::assertSame(0, $this->checks);
    }

    public function testAnExpiredPackageIsAskedForAgain(): void
    {
        $this->fetch()->start(3);
        $this->advance();
        $this->advance();
        $this->cloud->migration->expired = true;
        self::assertNull($this->advance());
        self::assertSame('package_not_available', $this->current()->fetch['problem']['code'] ?? null);

        $this->cloud->migration->expired = false;
        self::assertTrue($this->fetch()->retry());
        self::assertSame(0, $this->current()->received);
        $this->cloud->requests = [];
        $this->finish();

        self::assertSame(['POST ' . self::EXPORTS, 'GET export', 'GET 0-4'], array_slice($this->calls(), 0, 3));
        self::assertSame(ImportRun::UPLOADING, $this->current()->status);
    }

    public function testEverySliceNamesThePackageItContinues(): void
    {
        $this->fetch()->start(3);
        $this->advance();
        $this->advance();

        $sha256 = hash('sha256', $this->cloud->migration->package);
        foreach ($this->cloud->requestsTo('/package') as $request) {
            self::assertSame('"' . $sha256 . '"', $request['headers']['If-Range'] ?? null);
        }
    }

    public function testAFailedExportStopsAndARetryAsksForANewOne(): void
    {
        $this->cloud->migration->exportOutcome = 'failed';
        $this->fetch()->start(3);
        $this->finish();
        self::assertSame('interrupted', $this->current()->fetch['problem']['code'] ?? null);

        $this->cloud->migration->exportOutcome = 'done';
        $this->queued = [];
        self::assertTrue($this->fetch()->retry());
        self::assertSame([self::RUN], $this->queued);
        self::assertNull($this->current()->fetch['problem'] ?? null);
        $this->cloud->requests = [];
        $this->finish();

        self::assertSame('POST ' . self::EXPORTS, $this->calls()[0]);
        self::assertSame(ImportRun::UPLOADING, $this->current()->status);
    }

    public function testASuspendedTenantStillGetsItsData(): void
    {
        $this->cloud->suspended = true;
        $this->fetch()->start(3);

        $this->finish();

        self::assertSame(ImportRun::UPLOADING, $this->current()->status);
    }

    public function testARefusalStopsWithTheCloudsCode(): void
    {
        $this->cloud->migration->tenant = false;
        $this->fetch()->start(3);

        self::assertNull($this->advance());

        self::assertSame('tenant_not_found', $this->current()->fetch['problem']['code'] ?? null);
    }

    public function testStartingNeedsCloudModeAConnectionAndNoOtherDownload(): void
    {
        $this->options->values[OptionNames::MODE] = CloudMode::LOCAL;
        self::assertSame(ImportRefused::NOT_CLOUD, $this->refusal(fn () => $this->fetch()->start(1)));

        $this->options->values[OptionNames::MODE] = CloudMode::CLOUD;
        self::assertSame(ImportRefused::NOT_CONNECTED, $this->refusal(fn () => $this->fetch(5, false)->start(1)));

        $this->jobRunning = true;
        self::assertSame(ImportRefused::FETCH_RUNNING, $this->refusal(fn () => $this->fetch()->start(1)));
        self::assertSame([], $this->queued);
        self::assertSame([], $this->cloud->requests);
    }

    private function refusal(callable $action): string
    {
        try {
            $action();
        } catch (ImportRefused $refused) {
            return $refused->reason;
        }
        self::fail('The action is refused.');
    }

    /**
     * Runs jobs until the download stops asking for one, as the queue would.
     */
    private function finish(int $slice = 5): void
    {
        for ($i = 0; $i < 20; ++$i) {
            try {
                if (null === $this->advance($slice)) {
                    return;
                }
            } catch (RetryLater) {
                // The next attempt.
            }
        }
    }

    private function advance(int $slice = 5): ?int
    {
        return $this->fetch($slice)->advance(self::RUN, Deadline::in($this->clock, 20000));
    }

    private function fetch(int $slice = 5, bool $connected = true): CloudFetch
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
            $connected ? new SiteKey(MockCloud::KEY_ID, Secret::of(MockCloud::KEY_SECRET)) : null,
            Secret::of(MockCloud::WIDGET_SECRET)
        ));
        $store = new ImportRunStore($this->options);

        return new CloudFetch(
            $store,
            new ExportStorage($this->base),
            new CloudMode($this->options),
            static fn (): CloudClient => $client,
            function (int $userId) use ($store): ImportRun {
                // As CloudImport::beginFetch().
                $run = new ImportRun(
                    self::RUN,
                    ImportRun::FETCHING,
                    $this->clock->milliseconds(),
                    self::DIRECTORY,
                    'quelora-cloud.zip',
                    0
                );
                $run->fetch = [
                    'phase' => 'export',
                    'exportId' => null,
                    'sha256' => '',
                    'by' => $userId,
                    'problem' => null,
                ];
                $store->save($run);

                return $run;
            },
            function (): void {
                ++$this->checks;
            },
            function (string $id): void {
                $this->queued[] = $id;
            },
            fn (): bool => $this->jobRunning,
            $this->clock,
            $slice,
            CloudFetch::FOLLOW_DELAY_MS
        );
    }

    /**
     * The same cloud, reachable again.
     */
    private function cloudLike(MockCloud $old): MockCloud
    {
        $cloud = (new MockCloud(self::NOW))->complete();
        $cloud->migration = $old->migration;

        return $cloud;
    }

    private function current(): ImportRun
    {
        $run = (new ImportRunStore($this->options))->load();
        self::assertNotNull($run);

        return $run;
    }

    private function file(): string
    {
        return $this->base . '/' . self::DIRECTORY . '/' . ImportSteps::PACKAGE;
    }

    /**
     * The calls, short: `GET <from>-<to>` for a slice of the package, `GET export` for a read of the export.
     *
     * @return list<string>
     */
    private function calls(): array
    {
        return array_map(static function (array $request): string {
            $path = (string) parse_url($request['url'], PHP_URL_PATH);
            if (str_ends_with($path, '/package')) {
                return 'GET ' . substr((string) ($request['headers']['Range'] ?? ''), 6);
            }
            if (1 === preg_match('#/exports/[0-9a-f]{24}$#', $path)) {
                return $request['method'] . ' export';
            }

            return $request['method'] . ' ' . $path;
        }, $this->cloud->requests);
    }
}
