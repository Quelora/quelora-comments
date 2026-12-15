<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions;

use Quelora\Comments\Domain\Profiles\ProfileHooks;
use Quelora\Comments\Domain\Profiles\ProfileRelationsEraseJob;
use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\Events\DomainEvents;
use Quelora\Comments\Extensions\ExtensionHooks;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Extensions\PersonalDataHandler;
use Quelora\Comments\Infrastructure\Cache\WordPressObjectCache;
use Quelora\Comments\Infrastructure\Database\HookGuard;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Integrations\Privacy\PrivacyTools;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Integration\Integrations\Privacy\PrivacyTestCase;
use Quelora\Comments\Tests\Unit\Doubles\RecordingExtension;
use RuntimeException;
use WP_Error;

/**
 * The privacy callbacks of extensions (specs/gamification.md §11.1 item 8, §11.4) and the two member events that go
 * with them, through the tools and hooks Plugin builds: an extension's export is an exporter of its own, its data is
 * erased by the personal data eraser before the profile and when the account is deleted, and PROFILE_ERASED and
 * ACCOUNT_DELETED are delivered once.
 */
final class ExtensionPrivacyTest extends PrivacyTestCase
{
    private string $errorLog = '';

    private string $previousErrorLog = '';

    private ExtensionPoints $points;

    private RecordingExtension $recorder;

    /** Rows of the extension's own data, by profile id. @var array<string, int> */
    private array $rows = [];

    /** Whether the profile was still linked to its account when the extension's rows were erased. @var list<bool> */
    private array $linkedAtErasure = [];

    private bool $failErasure = false;

    /** @var list<string> */
    private array $log = [];

    public function set_up(): void
    {
        parent::set_up();
        $this->points = new ExtensionPoints(function (string $line): void {
            $this->log[] = $line;
        });
        $this->recorder = RecordingExtension::into($this->points, function (ExtensionHooks $hooks): void {
            $hooks->personalData($this->handler());
        });
    }

    public function test_the_extensions_export_is_an_exporter_of_its_own(): void
    {
        $this->buildScenario();
        $this->rows[$this->member->id] = 3;

        $exporters = $this->extensionTools()->addExporters([]);
        $this->assertIsArray($exporters);
        $exporter = $exporters['quelora-comments-ext-' . RecordingExtension::ID];
        $this->assertSame('Recorder points', $exporter['exporter_friendly_name']);
        $first = $exporter['callback'](self::EMAIL, 1);
        $second = $exporter['callback'](self::EMAIL, 2);

        $this->assertSame(['data' => [$this->item(1), $this->item(2)], 'done' => false], $first);
        $this->assertSame(['data' => [$this->item(3)], 'done' => true], $second);
        $this->assertSame(['data' => [], 'done' => true], $exporter['callback']('nobody@example.org', 1));
    }

    public function test_without_extensions_the_exporters_are_the_plugins_own(): void
    {
        $exporters = $this->tools()->addExporters([]);
        $this->assertIsArray($exporters);

        foreach (array_keys($exporters) as $key) {
            $this->assertStringStartsNotWith('quelora-comments-ext-', (string) $key);
        }
    }

    public function test_a_failing_export_asks_for_the_export_to_run_again(): void
    {
        $this->buildScenario();
        $this->rows[$this->member->id] = -1;

        $exporters = $this->extensionTools()->addExporters([]);
        $this->assertIsArray($exporters);
        $response = $exporters['quelora-comments-ext-' . RecordingExtension::ID]['callback'](self::EMAIL, 1);

        $this->assertInstanceOf(WP_Error::class, $response);
        $this->assertCount(1, $this->log);
    }

    public function test_the_eraser_erases_the_extensions_data_before_the_profile_and_tells_it_once(): void
    {
        $this->buildScenario();
        $this->rows[$this->member->id] = 5;
        $this->rows[$this->other->id] = 2;

        // Pages of 2: the extension's rows take several pages, and the profile goes last.
        $this->erase(self::EMAIL, $this->extensionTools(2));

        $this->assertSame(0, $this->rows[$this->member->id]);
        $this->assertSame(2, $this->rows[$this->other->id], "Other members' data stays.");
        $this->assertNotContains(false, $this->linkedAtErasure);
        $this->assertTrue($this->reload($this->member)->isDeleted);
        $this->assertSame([DomainEvent::PROFILE_ERASED], $this->recorder->types());
        $event = $this->recorder->events[0];
        $this->assertSame($this->member->id, $event->target?->profileId);
        $this->assertSame($this->memberUser, $event->target?->wpUserId);
        $this->assertNull($event->actor);

        // A second run finds nobody: no second event.
        $this->erase(self::EMAIL, $this->extensionTools(2));
        $this->assertCount(1, $this->recorder->events);
    }

    public function test_a_failing_extension_erasure_keeps_the_profile_for_a_new_run(): void
    {
        $this->buildScenario();
        $this->rows[$this->member->id] = 1;
        $this->failErasure = true;

        $erasers = $this->extensionTools()->addErasers([]);
        $this->assertIsArray($erasers);
        $this->quietErrorLog();
        $response = call_user_func($erasers[PrivacyTools::ERASER]['callback'], self::EMAIL, 1);

        $this->assertInstanceOf(WP_Error::class, $response);
        $this->assertFalse($this->reload($this->member)->isDeleted);
        $this->assertSame([], $this->recorder->events);
    }

    public function test_deleting_the_account_erases_the_extensions_data_and_is_delivered(): void
    {
        $this->buildScenario();
        $this->rows[$this->member->id] = 3;
        $this->withoutTheLoadedPluginsCallback();
        $registry = new JobRegistry();
        $queue = new JobQueue(new JobRepository($this->db(), $this->tables), $registry, $this->ids, $this->clock);
        $job = Plugin::profileRelationsEraseJob(
            $this->db(),
            $this->tables,
            $this->clock,
            $queue,
            $this->transaction,
            new WordPressObjectCache(),
            ProfileRelationsEraseJob::BATCH,
            $this->points
        );
        $hooks = Plugin::profileHooks(
            $this->profiles(),
            $this->clock,
            new HookGuard(function (string $line): void {
                $this->log[] = $line;
            }, static fn (): bool => false),
            $job,
            DomainEvents::withProfiles($this->points, $this->transaction, $this->ids, $this->clock, $this->profiles())
        );
        add_action('deleted_user', [$hooks, 'onDeletedUser']);

        require_once ABSPATH . 'wp-admin/includes/user.php';
        if (is_multisite()) {
            require_once ABSPATH . 'wp-admin/includes/ms.php';
            wpmu_delete_user($this->memberUser);
        } else {
            wp_delete_user($this->memberUser);
        }

        $this->assertSame(0, $this->rows[$this->member->id]);
        $this->assertSame([DomainEvent::ACCOUNT_DELETED], $this->recorder->types());
        $event = $this->recorder->events[0];
        $this->assertSame($this->member->id, $event->target?->profileId);
        $this->assertSame($this->memberUser, $event->target?->wpUserId);
        $this->assertSame([], $this->log);
        $this->assertSame(0, $this->countRows(TableRegistry::PROFILE_LIKES, 'profile_id', $this->member->id));
    }

    private function extensionTools(int $batch = 100): PrivacyTools
    {
        return Plugin::privacyTools(
            $this->db(),
            $this->tables,
            $this->clock,
            $this->transaction,
            new WordPressObjectCache(),
            $batch,
            2,
            $this->points
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function item(int $n): array
    {
        return [
            'group_id' => 'quelora-comments-ext-recorder',
            'group_label' => 'Recorder points',
            'item_id' => 'recorder-' . $n,
            'data' => [['name' => 'Row', 'value' => (string) $n]],
        ];
    }

    private function handler(): PersonalDataHandler
    {
        $test = $this;

        return new class ($test) implements PersonalDataHandler {
            public function __construct(private ExtensionPrivacyTest $test)
            {
            }

            public function exporterName(): string
            {
                return 'Recorder points';
            }

            public function export(string $profileId, int $page): array
            {
                return $this->test->exportRows($profileId, $page);
            }

            public function erase(string $profileId, int $limit): int
            {
                return $this->test->eraseRows($profileId, $limit);
            }
        };
    }

    /**
     * The handler's export: two rows a page.
     *
     * @return array{data: list<array<string, mixed>>, done: bool}
     */
    public function exportRows(string $profileId, int $page): array
    {
        $count = $this->rows[$profileId] ?? 0;
        if ($count < 0) {
            throw new RuntimeException('broken store');
        }
        $data = [];
        for ($n = ($page - 1) * 2 + 1; $n <= min($count, $page * 2); $n++) {
            $data[] = $this->item($n);
        }

        return ['data' => $data, 'done' => $page * 2 >= $count];
    }

    /**
     * The handler's erasure.
     */
    public function eraseRows(string $profileId, int $limit): int
    {
        if ($this->failErasure) {
            throw new RuntimeException('broken store');
        }
        $profile = $this->profiles()->findById($profileId);
        $this->linkedAtErasure[] = null !== $profile && null !== $profile->wpUserId;
        $erased = min($limit, $this->rows[$profileId] ?? 0);
        $this->rows[$profileId] = ($this->rows[$profileId] ?? 0) - $erased;

        return $erased;
    }

    /**
     * Unhooks the `deleted_user` callback of the plugin the suite loaded (UserDeletionRelationsTest does the same).
     */
    private function withoutTheLoadedPluginsCallback(): void
    {
        global $wp_filter;
        if (!isset($wp_filter['deleted_user'])) {
            return;
        }
        foreach ($wp_filter['deleted_user']->callbacks as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                $function = $callback['function'];
                if (is_array($function) && $function[0] instanceof ProfileHooks) {
                    remove_action('deleted_user', $function, $priority);
                }
            }
        }
    }

    /**
     * Sends the server's error log to a file of the test until it ends: the failure this test causes is logged.
     */
    private function quietErrorLog(): void
    {
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'qlc-ext-log');
        $this->previousErrorLog = (string) ini_set('error_log', $this->errorLog);
    }

    public function tear_down(): void
    {
        if ('' !== $this->errorLog) {
            ini_set('error_log', $this->previousErrorLog);
            unlink($this->errorLog);
            $this->errorLog = '';
        }
        parent::tear_down();
    }
}
