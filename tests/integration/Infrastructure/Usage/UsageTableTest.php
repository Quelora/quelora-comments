<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Usage;

use Quelora\Comments\Infrastructure\Database\HookGuard;
use Quelora\Comments\Infrastructure\Database\Migrations;
use Quelora\Comments\Infrastructure\Database\Schema\CreateUsageTable;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Usage\UsageDelta;
use Quelora\Comments\Infrastructure\Usage\UsageHourly;
use Quelora\Comments\Infrastructure\Usage\UsageRepository;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;
use WP_UnitTestCase;

/**
 * Migration 10 and the usage table (stage 10): the upsert adds counters and keeps the peak, the days are summed in the
 * site's timezone, and the hourly event records the job queue and deletes the hours older than 90 days.
 */
final class UsageTableTest extends WP_UnitTestCase
{
    private const HOUR = 3600;

    private UsageRepository $usage;

    public function set_up(): void
    {
        parent::set_up();
        global $wpdb;
        $tables = new TableRegistry($wpdb->prefix);
        $this->usage = new UsageRepository($wpdb, $tables);
        $wpdb->query($wpdb->prepare('DELETE FROM %i', $tables->name(TableRegistry::USAGE)));
        $wpdb->query($wpdb->prepare('DELETE FROM %i', $tables->name(TableRegistry::JOBS)));
    }

    public function test_the_table_is_migration_10(): void
    {
        global $wpdb;
        $migration = Migrations::all($wpdb)[9];

        $this->assertInstanceOf(CreateUsageTable::class, $migration);
        $this->assertSame(10, $migration->version());
        $this->assertSame(TableRegistry::USAGE, CreateUsageTable::TABLE);
        $this->assertContains($wpdb->prefix . 'quelora_usage', (new TableRegistry($wpdb->prefix))->all());
    }

    public function test_the_upsert_adds_counters_and_keeps_the_peak(): void
    {
        $hour = 1800000000 - 1800000000 % self::HOUR;
        $this->usage->add($hour, [
            new UsageDelta('rest.threads.read', 10, 1, 4000, 3, 0, 20000),
            new UsageDelta('spend.translation', 1, 0, 0, 0, 300),
        ]);
        $this->usage->add($hour, [new UsageDelta('rest.threads.read', 10, 1, 6000, 5, 0, 10000)]);
        $this->usage->add($hour + self::HOUR, [new UsageDelta('rest.threads.read', 10, 1, 1000, 1, 0, 30000)]);

        $days = $this->usage->days($hour, 0);
        $this->assertCount(2, $days, 'Two metrics of one day.');
        $threads = $days[0];
        $this->assertSame('rest.threads.read', $threads['metric']);
        $this->assertSame(intdiv($hour, 86400), $threads['day']);
        $this->assertSame([30, 3, 11000, 9, 30000], [
            $threads['events'],
            $threads['samples'],
            $threads['time_us'],
            $threads['queries'],
            $threads['peak'],
        ]);
        $this->assertSame(300, $days[1]['units']);
        $this->assertSame($hour + self::HOUR, $this->usage->latestHour('rest.threads.read'));
        $this->assertNull($this->usage->latestHour('spend.push'));
    }

    public function test_days_follow_the_sites_offset(): void
    {
        $midnight = 1800000000 - 1800000000 % 86400;
        $this->usage->add($midnight - self::HOUR, [new UsageDelta('spend.email', 1)]);
        $this->usage->add($midnight, [new UsageDelta('spend.email', 1)]);

        $this->assertCount(2, $this->usage->days(0, 0), 'UTC: two days.');
        $east = $this->usage->days(0, 2 * self::HOUR);
        $this->assertCount(1, $east, 'Two hours east of UTC both hours are one local day.');
        $this->assertSame(2, $east[0]['events']);
    }

    public function test_the_hourly_event_records_the_queue_and_purges_old_hours(): void
    {
        global $wpdb;
        $tables = new TableRegistry($wpdb->prefix);
        $now = 1800000000;
        $clock = new FixedClock($now * 1000);
        $old = $now - UsageHourly::RETENTION_DAYS * 86400 - self::HOUR;
        for ($hour = 0; $hour < 5; ++$hour) {
            $this->usage->add($old - $hour * self::HOUR, [new UsageDelta('spend.email', 1)]);
        }
        $this->usage->add($now - 89 * 86400, [new UsageDelta('spend.email', 1)]);
        $jobs = $tables->name(TableRegistry::JOBS);
        $at = static fn (int $seconds): string => SqlDateTime::fromMilliseconds($seconds * 1000);
        foreach (
            [
                // Due and waiting: the backlog.
                ['pending', $now - 600, null],
                ['pending', $now - 60, null],
                // Not due yet.
                ['pending', $now + 600, null],
                // Started in the last hour, 120 s and 30 s after their time.
                ['success', $now - 1800, $now - 1680],
                ['success', $now - 900, $now - 870],
                // Started before the last hour.
                ['success', $now - 9000, $now - 5000],
            ] as $index => [$status, $runAfter, $started]
        ) {
            $wpdb->insert($jobs, [
                '_id' => str_pad((string) $index, 24, '0', STR_PAD_LEFT),
                'type' => 'test',
                'payload' => '{}',
                'status' => $status,
                'run_after' => $at($runAfter),
                'started_at' => null === $started ? null : $at($started),
                'created_at' => $at($now - 9999),
                'updated_at' => $at($now - 9999),
            ]);
        }
        $hourly = new UsageHourly(
            $this->usage,
            new JobRepository($wpdb, $tables),
            $clock,
            new HookGuard(static function (string $message): void {
                throw new \RuntimeException($message);
            }, static fn (): bool => false),
            2
        );

        $hourly->run();

        $rows = array_column($this->usage->days(0, 0), null, 'metric');
        $this->assertSame([1, 2, 2], [
            $rows['jobs.backlog']['samples'],
            $rows['jobs.backlog']['units'],
            $rows['jobs.backlog']['peak'],
        ]);
        $this->assertSame([2, 150, 120], [
            $rows['jobs.lateness']['samples'],
            $rows['jobs.lateness']['units'],
            $rows['jobs.lateness']['peak'],
        ]);
        $this->assertSame(1, $rows['spend.email']['events'], 'Older than 90 days: deleted, in batches of 2.');
    }

    public function test_the_hourly_event_is_scheduled_once(): void
    {
        global $wpdb;
        $hourly = new UsageHourly(
            $this->usage,
            new JobRepository($wpdb, new TableRegistry($wpdb->prefix)),
            new FixedClock(0),
            new HookGuard(static function (string $message): void {
            }, static fn (): bool => false)
        );
        UsageHourly::unschedule();

        $hourly->schedule();
        $first = wp_next_scheduled(UsageHourly::HOOK);
        $hourly->schedule();

        $this->assertNotFalse($first);
        $this->assertSame($first, wp_next_scheduled(UsageHourly::HOOK), 'Scheduled once.');
        $this->assertSame('hourly', wp_get_schedule(UsageHourly::HOOK));
        UsageHourly::unschedule();
        $this->assertFalse(wp_next_scheduled(UsageHourly::HOOK));
        $hourly->schedule();
    }
}
