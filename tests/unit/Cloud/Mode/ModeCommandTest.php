<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Mode;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Admin\CloudLoginSetup;
use Quelora\Comments\Cloud\Cli\ModeCommand;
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
use Quelora\Comments\Cloud\Migration\CloudMigration;
use Quelora\Comments\Cloud\Migration\MigrationMessages;
use Quelora\Comments\Cloud\Migration\MigrationStore;
use Quelora\Comments\Cloud\Migration\UploadRecord;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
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
 * `wp quelora-comments mode`: the move to Quelora Cloud and back through WP-CLI (stage 5.7), what it prints and that
 * a refusal stops with its reason.
 */
final class ModeCommandTest extends TestCase
{
    private const SHA = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    private InMemoryOptionStore $options;

    private FakeMigrationExport $export;

    private FakeMigrationUpload $upload;

    private int $pauses = 0;

    private MockCloud $cloud;

    /** @var list<string> */
    private array $output = [];

    private int $queueRuns = 0;

    private bool $development = true;

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>|null}> */
    private array $adminCalls = [];

    /** @var list<array{0: int, 1: array<string, mixed>}> */
    private array $adminAnswers = [];

    /** @var list<string|null> */
    private array $inputs = [];

    private string $input = '';

    /** @var list<array{last: int, checked: int, trashed: int, unlinked: int, more: bool}> */
    private array $batches = [];

    private int $recounts = 0;

    /** @var list<array{0: int, 1: int}> */
    private array $batchCalls = [];

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
        TestTerms::accept($this->options);
        $this->options->values[OptionNames::CLIENT_ID] = MockCloud::CID;
        $this->export = new FakeMigrationExport();
        $this->upload = new FakeMigrationUpload();
        $this->cloud = (new MockCloud())->complete();
    }

    public function testStatusPrintsTheStepsAndTheChecklist(): void
    {
        $this->command()->status([], []);

        self::assertSame(
            'Steps: start todo, export todo, connect todo, upload todo, switch todo.',
            $this->output[0]
        );
        self::assertSame('Export: idle.', $this->output[1]);
        self::assertContains(
            '  migration: fail (not_migrating) The site is not moving to Quelora Cloud: start the migration first.',
            $this->output
        );
        self::assertSame('success: Mode: local', end($this->output));
    }

    public function testWithoutTheAcceptedTermsTheMoveDoesNotStart(): void
    {
        unset($this->options->values[OptionNames::CLOUD_TERMS]);

        $this->command()->start([], []);

        self::assertSame(['error: ' . CloudTermsRequired::MESSAGE], $this->take());
        self::assertSame(CloudMode::LOCAL, (new CloudMode($this->options))->current());
    }

    public function testTheMoveAndTheWayBack(): void
    {
        $this->command()->start([], []);
        self::assertSame(['success: Mode: migrating. Export the site\'s data next.'], $this->take());

        // The export, waiting for it: the queue runs until the package is ready.
        $this->export->status = 'idle';
        $command = $this->command(function (): void {
            if (++$this->queueRuns >= 2) {
                $this->export->finish(self::SHA);
            }
        });
        $command->export([], ['wait' => '1']);
        self::assertSame(2, $this->queueRuns);
        $lines = $this->take();
        self::assertSame('Export: done (1/2 steps).', $lines[0]);
        self::assertStringContainsString('SHA-256 ' . self::SHA, $lines[1]);
        self::assertStringStartsWith('success: The package is ready.', $lines[2]);

        $this->command()->package([], []);
        self::assertSame(['/tmp/package.zip'], $this->take());

        $this->command()->handover([], ['sha256' => 'nope']);
        self::assertStringStartsWith('error: Give the package\'s SHA-256', $this->take()[0]);
        $this->command()->handover([], ['sha256' => self::SHA]);
        self::assertStringStartsWith('success: Hand-over confirmed.', $this->take()[0]);

        // Not connected yet: the switch is blocked and says why.
        $this->command()->switch([CloudMode::CLOUD], []);
        $error = $this->take()[0];
        self::assertStringStartsWith('error: The switch to Quelora Cloud is blocked. not_connected:', $error);
        self::assertSame(CloudMode::MIGRATING, (new CloudMode($this->options))->current());

        $this->connect();
        // A development site without the privacy routes: the warning must be acknowledged.
        $this->command()->switch([CloudMode::CLOUD], []);
        $error = $this->take()[0];
        self::assertStringStartsWith('error: The switch has warnings to acknowledge. privacy_unavailable:', $error);
        self::assertStringEndsWith('Accept them with --acknowledge=privacy_unavailable.', $error);

        $this->command()->switch([CloudMode::CLOUD], ['acknowledge' => 'privacy_unavailable']);
        $lines = $this->take();
        self::assertStringStartsWith('warning: Quelora Cloud does not offer the export and erasure', $lines[0]);
        self::assertSame('success: Mode: cloud', $lines[1]);

        $this->command()->switch([CloudMode::LOCAL], []);
        self::assertStringEndsWith(
            'Accept them with --acknowledge=cloud_data_not_imported.',
            $this->take()[0]
        );
        $this->command()->switch([CloudMode::LOCAL], ['acknowledge' => 'cloud_data_not_imported']);
        self::assertSame(['success: Mode: local'], $this->take());
        self::assertNotNull((new MigrationStore($this->options))->load()?->returnedAt);
    }

    public function testUploadWaitsForTheCloudsImportAndPrintsItsReport(): void
    {
        $this->readyToUpload();
        $command = $this->command(function (): void {
            if (++$this->queueRuns >= 3) {
                $this->endUpload(UploadRecord::DONE, null);
            }
        });

        $command->upload([], ['wait' => '1']);

        self::assertSame(3, $this->queueRuns);
        self::assertSame(2, $this->pauses);
        self::assertCount(1, $this->upload->queued);
        self::assertSame([
            'Upload: done, 1234 of 1234 bytes in Quelora Cloud, cloud import done.',
            '  comments: 3 inserted, 0 updated, 1 unchanged, 0 removed, 1 skipped.',
            'warning: Not imported by Quelora Cloud: gamificationledgers.',
            'warning: Quelora Cloud skipped documents of the package, which are not in Quelora Cloud: 1 in all,'
                . " comments 1 (reasons in the cloud's sample: duplicate_key 1)."
                . ' The switch asks to acknowledge it (cloud_skipped).',
            'success: Quelora Cloud imported the package. Switch to cloud mode next.',
        ], $this->take());

        $this->command()->status([], []);
        self::assertSame('Steps: start done, export done, connect done, upload done, switch todo.', $this->output[0]);
        self::assertContains(
            '  cloud_skipped: warn (cloud_skipped) ' . MigrationMessages::text(CloudMigration::CLOUD_SKIPPED)
                . " comments 1 (reasons in the cloud's sample: duplicate_key 1).",
            $this->output
        );
    }

    public function testUploadPrintsWhyItStopped(): void
    {
        $this->readyToUpload();

        $this->command()->upload([], []);
        self::assertSame(
            ['success: The upload is queued. Follow it with `wp quelora-comments mode status`.'],
            $this->take()
        );
        $this->command()->upload([], []);
        self::assertSame(['error: The package is being uploaded to Quelora Cloud, or imported there.'], $this->take());

        $this->upload->running = false;
        $this->command(function (): void {
            $this->endUpload(UploadRecord::FAILED, ['code' => 'tenant_suspended', 'message' => 'Suspended']);
        })->upload([], ['wait' => '1']);

        $lines = $this->take();
        self::assertSame('error: The upload did not finish: tenant_suspended (Suspended)', end($lines));
    }

    public function testTheManualHandOverIsForDevelopmentSitesOnly(): void
    {
        $this->readyToUpload();
        $this->development = false;

        $this->command()->handover([], ['sha256' => self::SHA]);

        self::assertStringStartsWith('error: ', $this->take()[0]);
        self::assertNull((new MigrationStore($this->options))->load()?->handover);
    }

    public function testCancelAndUnknownModes(): void
    {
        $this->command()->cancel([], []);
        self::assertStringStartsWith('error: The site is not moving to Quelora Cloud', $this->take()[0]);
        $this->command()->start([], []);
        $this->take();
        $this->command()->cancel([], []);
        self::assertSame(['success: Mode: local'], $this->take());

        $this->command()->switch(['migrating'], []);
        self::assertSame(['error: The mode is local or cloud.'], $this->take());
        $this->command()->package([], []);
        self::assertStringStartsWith('error: The migration has no finished export package', $this->take()[0]);
    }

    public function testRecountRunsOutsideCloudModeOnly(): void
    {
        $this->command()->recount([], []);
        self::assertSame(1, $this->recounts);
        self::assertSame(['success: The counters of the posts, comments and profiles are recomputed.'], $this->take());

        $this->options->values[OptionNames::MODE] = CloudMode::CLOUD;
        $this->command()->recount([], []);
        self::assertSame(1, $this->recounts);
        self::assertSame(
            ['error: The site is in cloud mode, so its own tables are not in use: switch back to local mode first.'],
            $this->take()
        );
    }

    public function testReconcileRunsEveryBatchOutsideCloudMode(): void
    {
        $this->batches = [
            ['last' => 7, 'checked' => 2, 'trashed' => 1, 'unlinked' => 0, 'more' => true],
            ['last' => 9, 'checked' => 1, 'trashed' => 1, 'unlinked' => 1, 'more' => false],
        ];

        $this->command()->reconcile([], []);

        self::assertSame([[0, ModeCommand::RECONCILE_BATCH], [7, ModeCommand::RECONCILE_BATCH]], $this->batchCalls);
        self::assertSame(
            ['success: Checked 3 linked posts: 2 moved to the trash, 1 unlinked from deleted WordPress posts.'],
            $this->take()
        );

        // A storage error stops it with a message.
        $this->command()->reconcile([], []);
        self::assertSame(['error: The site\'s data cannot be read or written.'], $this->take());

        // In cloud mode the local handlers are off and the tables frozen (D96): nothing runs.
        $this->options->values[OptionNames::MODE] = CloudMode::CLOUD;
        $this->batchCalls = [];
        $this->command()->reconcile([], []);
        self::assertSame(['error: The site is in cloud mode: switch back to local mode first.'], $this->take());
        self::assertSame([], $this->batchCalls);
    }

    /**
     * @return list<string>
     */
    private function take(): array
    {
        $output = $this->output;
        $this->output = [];

        return $output;
    }

    public function testConnectReadsTheStringFromTheEnvironmentOrStandardInput(): void
    {
        $this->input = "  qc2.string\n";
        $this->adminAnswers = [[200, ['success' => true, 'cidAdopted' => true, 'cloudSettings' => [
            'applied' => false,
            'code' => 'site_key_missing',
        ]]]];

        $this->command()->connect([], ['from-env' => 'QUELORA_CONNECTION', 'dashboard-api-url' => 'https://d.test']);

        $this->assertSame(['QUELORA_CONNECTION'], $this->inputs);
        $this->assertSame(
            [['POST', '/cloud/connect', ['connectionString' => 'qc2.string', 'dashboardApiUrl' => 'https://d.test']]],
            $this->adminCalls
        );
        $this->assertSame([
            'The site adopted the client id of the connection string.',
            'warning: Quelora Cloud did not take the login values (site_key_missing); the switch sets them again.',
            'success: Connected. Test the connection next: `wp quelora-comments mode test`.',
        ], $this->output);
        $this->assertStringNotContainsString('qc2.string', implode("\n", $this->output));

        $this->output = [];
        $this->input = '';
        $this->command()->connect([], []);
        $this->assertSame([null], array_slice($this->inputs, 1));
        $this->assertSame(
            ['error: No connection string: give it on standard input or name its variable with --from-env.'],
            $this->output
        );
        $this->assertCount(1, $this->adminCalls);
    }

    public function testConnectAndTestPrintTheRefusals(): void
    {
        $this->input = 'qc2.string';
        $this->adminAnswers = [
            [401, ['code' => 'rest_not_logged_in']],
            [422, ['success' => false, 'code' => 'invalid_string', 'error' => 'Not a connection string.']],
            [409, ['success' => false, 'code' => 'not_connected', 'error' => 'Not connected.']],
        ];

        $this->command()->connect([], []);
        $this->command()->connect([], []);
        $this->command()->test([], []);

        $this->assertSame([
            'error: Run it as an administrator: add --user=<login>.',
            'error: Not a connection string. (invalid_string)',
            'error: Not connected. (not_connected)',
        ], $this->output);
    }

    public function testTestPrintsTheSteps(): void
    {
        $this->adminAnswers = [
            [200, ['success' => true, 'complete' => true, 'steps' => [
                ['id' => 'whoami', 'status' => 'pass', 'code' => 'ok'],
                ['id' => 'cors', 'status' => 'pass', 'code' => 'ok'],
            ]]],
            [200, ['success' => false, 'complete' => false, 'steps' => [
                ['id' => 'whoami', 'status' => 'pass', 'code' => 'ok'],
                ['id' => 'cors', 'status' => 'fail', 'code' => 'cors_origin_missing'],
            ]]],
            [200, ['success' => false, 'complete' => true, 'steps' => [
                ['id' => 'whoami', 'status' => 'fail', 'code' => 'http_401'],
            ]]],
        ];

        $this->command()->test([], []);
        $this->command()->test([], []);
        $this->command()->test([], []);

        $this->assertCount(3, $this->adminCalls);
        $this->assertSame(['POST', '/cloud/test', null], $this->adminCalls[2]);
        $this->assertSame([
            '  whoami: pass (ok)',
            '  cors: pass (ok)',
            'success: The connection works.',
            '  whoami: pass (ok)',
            '  cors: fail (cors_origin_missing)',
            'success: The connection works; CORS is set by the switch to cloud mode.',
            '  whoami: fail (http_401)',
            'error: The connection test failed: `wp quelora-comments mode status` says whether it blocks the switch.',
        ], $this->output);
    }

    private function readyToUpload(): void
    {
        $this->command()->start([], []);
        $this->command()->export([], []);
        $this->export->finish(self::SHA);
        $this->connect();
        $this->take();
    }

    /**
     * Ends the upload as the uploader's job would.
     *
     * @param array{code: string, message: string}|null $problem
     */
    private function endUpload(string $status, ?array $problem): void
    {
        $store = new MigrationStore($this->options);
        $state = $store->load();
        self::assertNotNull($state);
        $upload = (array) $state->upload;
        $upload['status'] = $status;
        $upload['problem'] = $problem;
        if (UploadRecord::DONE === $status) {
            $upload['received'] = $upload['size'];
            $upload['cloud'] = ['status' => 'done', 'progress' => null, 'duplicate' => false];
            $upload['report'] = [
                'collections' => [
                    'comments' => ['inserted' => 3, 'updated' => 0, 'unchanged' => 1, 'removed' => 0, 'skipped' => 1],
                ],
                'skipped' => [
                    ['collection' => 'comments', 'id' => str_repeat('c', 24), 'reason' => 'duplicate_key', 'line' => 4],
                ],
                'notImported' => ['gamificationledgers'],
                'warnings' => [],
            ];
            $state->handover = ['at' => 1, 'by' => 0, 'file' => $upload['file'], 'size' => $upload['size'],
                'sha256' => $upload['sha256'], 'importId' => 'eeeeeeeeeeeeeeeeeeeeeeee', 'report' => $upload['report']];
        }
        $state->upload = $upload;
        $store->save($state);
        $this->upload->running = false;
    }

    private function connect(): void
    {
        $status = new CloudStatus($this->options);
        $status->recordIntegration(['privacy' => false], '1');
        $this->store()->save(new CloudConnection(
            MockCloud::CID,
            MockCloud::DASHBOARD,
            MockCloud::PUBLIC_API,
            new SiteKey(MockCloud::KEY_ID, Secret::of(MockCloud::KEY_SECRET)),
            Secret::of(MockCloud::WIDGET_SECRET)
        ));
        $status->recordTest(['success' => true, 'complete' => true, 'steps' => [
            ['id' => 'whoami', 'status' => 'pass', 'code' => 'ok'],
        ]], 1800000000);
    }

    private function command(?\Closure $runQueue = null): ModeCommand
    {
        $line = function (string $prefix): \Closure {
            return function (string $message) use ($prefix): void {
                $this->output[] = ('' === $prefix ? '' : $prefix . ': ') . $message;
            };
        };

        return new ModeCommand(
            new CloudMode($this->options),
            fn (): CloudMigration => $this->migration(),
            $line(''),
            $line('success'),
            $line('error'),
            $line('warning'),
            $runQueue ?? static function (): void {
            },
            static fn (): int => 1800000000,
            function (string $method, string $path, ?array $body): array {
                $this->adminCalls[] = [$method, $path, $body];

                return array_shift($this->adminAnswers) ?? [500, []];
            },
            function (?string $variable): string {
                $this->inputs[] = $variable;

                return $this->input;
            },
            function (int $after, int $limit): array {
                $this->batchCalls[] = [$after, $limit];
                $batch = array_shift($this->batches);
                if (null === $batch) {
                    throw new DatabaseError('Could not read the posts.');
                }

                return $batch;
            },
            function (): void {
                ++$this->pauses;
            },
            function (): void {
                ++$this->recounts;
            }
        );
    }

    private function migration(): CloudMigration
    {
        $status = new CloudStatus($this->options);
        $dev = new CloudDevOverrides($this->options, static fn (): string => 'production');

        return new CloudMigration(
            new CloudMode($this->options),
            $this->options,
            new MigrationStore($this->options),
            new CloudModeSwitch(
                $this->options,
                $this->store(),
                new CloudClients(
                    $this->cloud,
                    new CloudSigner(static fn (): int => 1800000000, static fn (): string => 'https://site.test'),
                    $status,
                    $dev,
                    static fn (): float => 1800000000.0
                ),
                new ClientId($this->options),
                new CloudLoginSetup(new FakeAdminSite()),
                new CloudConfigVersion($this->options),
                $status,
                TestTerms::of($this->options),
                fn (): bool => $this->development
            ),
            $this->store(),
            new ClientId($this->options),
            $status,
            TestTerms::of($this->options),
            $this->export,
            static fn (int $since): string => 'same',
            fn (): bool => $this->development,
            static fn (): bool => false,
            new ObjectIdGenerator(static fn (): int => 1800000000, "\x01\x02\x03\x04\x05", 1),
            new FixedClock(1800000000000),
            null,
            $this->upload
        );
    }

    private function store(): CloudConnectionStore
    {
        return new CloudConnectionStore(
            $this->options,
            new SecretCipher(FixedKeySource::vectorKey()),
            new CloudDevOverrides($this->options, static fn (): string => 'production')
        );
    }
}
