<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Usage;

use DateTimeImmutable;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\Repository\Audio\AudioRepository;
use Quelora\Comments\Infrastructure\Database\SystemClock;
use Quelora\Comments\Infrastructure\Database\HookGuard;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Usage\RequestSampler;
use Quelora\Comments\Infrastructure\Usage\UsageBuffer;
use Quelora\Comments\Infrastructure\Usage\UsageHooks;
use Quelora\Comments\Infrastructure\Usage\UsageHourly;
use Quelora\Comments\Infrastructure\Usage\UsageRepository;
use wpdb;

/**
 * Builds the usage measures and their readers with their production dependencies (stage 10). Building reads nothing.
 * Public so the integration tests build what the plugin builds.
 */
final class UsageServices
{
    /**
     * The hooks that measure: the REST sampler, the outside calls, the buffer's write and the hourly event.
     */
    public static function hooks(
        wpdb $db,
        TableRegistry $tables,
        JobRepository $jobs,
        Clock $clock,
        HookGuard $guard
    ): UsageHooks {
        $buffer = new UsageBuffer(static fn (): int => time());
        $usage = new UsageRepository($db, $tables);

        return new UsageHooks(
            $buffer,
            new RequestSampler(
                $buffer,
                static fn (): int => UsageReport::sampleRate(),
                static fn (int $rate): bool => 1 === random_int(1, $rate),
                static fn (): int => (int) $db->num_queries,
                static fn (): ?int => self::cronOverdue(time()),
                static fn (): int => memory_get_peak_usage(true)
            ),
            $usage,
            new UsageHourly($usage, $jobs, $clock, $guard),
            $guard
        );
    }

    /**
     * What the Usage tab and the Site Health checks read.
     *
     * @param CloudMode $mode The site's mode.
     */
    public static function report(wpdb $db, TableRegistry $tables, JobRepository $jobs, CloudMode $mode): UsageReport
    {
        return new UsageReport(
            new UsageRepository($db, $tables),
            $jobs,
            static fn (): int => time(),
            static fn (): int => wp_timezone()->getOffset(new DateTimeImmutable('now')),
            static fn (): bool => CloudMode::CLOUD === $mode->current(),
            static fn (int $now): HostingFacts => HostingFacts::read($now),
            static fn (): int => UsageReport::sampleRate(),
            static fn (): array => (
                new AudioRepository($db, $tables, ObjectIdGenerator::fromSystem(), new SystemClock())
            )->totals()
        );
    }

    /**
     * Seconds the job queue's every-minute WP-Cron event is overdue at a time (0 when it is not due yet); null when
     * it is not scheduled. Reads the autoloaded cron option only.
     */
    public static function cronOverdue(int $now): ?int
    {
        $next = wp_next_scheduled(JobScheduler::RUN_HOOK);

        return false === $next ? null : max(0, $now - (int) $next);
    }
}
