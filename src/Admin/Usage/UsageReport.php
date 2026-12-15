<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Usage;

use Closure;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Usage\RequestSampler;
use Quelora\Comments\Infrastructure\Usage\UsageRepository;

/**
 * Reads what the Usage tab and the Site Health checks show (specs/usage-capacity.md §4): the last 90 days of the
 * usage table summed per day in the site's timezone, the hosting facts, the queue's backlog now, the mode, and the
 * advice. Three statements: the days, the backlog and the stored recordings of audio comments (the first stored media
 * of significant size).
 */
final class UsageReport
{
    /** @var Closure(): int */
    private Closure $now;

    /** @var Closure(): int */
    private Closure $offset;

    /** @var Closure(): bool */
    private Closure $cloud;

    /** @var Closure(int): HostingFacts */
    private Closure $facts;

    /** @var Closure(): int */
    private Closure $rate;

    /** @var (Closure(): array{recordings: int, bytes: int})|null */
    private ?Closure $audio;

    /**
     * @param UsageRepository            $usage  The usage table.
     * @param JobRepository              $jobs   The job queue.
     * @param Closure(): int             $now    The current Unix time.
     * @param Closure(): int             $offset The site's offset from UTC now, in seconds.
     * @param Closure(): bool            $cloud  Whether the site is in cloud mode.
     * @param Closure(int): HostingFacts $facts  The hosting facts at a time (HostingFacts::read()).
     * @param Closure(): int             $rate   The sampling rate (one request in N).
     * @param (Closure(): array{recordings: int, bytes: int})|null $audio The stored recordings of audio comments
     *                                                                     (plan specs/audio-comments.md §11); null
     *                                                                     for none.
     */
    public function __construct(
        private UsageRepository $usage,
        private JobRepository $jobs,
        Closure $now,
        Closure $offset,
        Closure $cloud,
        Closure $facts,
        Closure $rate,
        ?Closure $audio = null
    ) {
        $this->audio = $audio;
        $this->now = $now;
        $this->offset = $offset;
        $this->cloud = $cloud;
        $this->facts = $facts;
        $this->rate = $rate;
    }

    /**
     * The summary of the last days and the advice that follows from it.
     *
     * @param int $days Days read, 1 to UsageSummary::RANGE_DAYS (the Site Health checks read a week).
     * @return array{summary: UsageSummary, week: array<string, int>, facts: HostingFacts, advice: UsageAdvice,
     *               cloud: bool}
     * @throws DatabaseError
     */
    public function read(int $days = UsageSummary::RANGE_DAYS): array
    {
        $now = ($this->now)();
        $offset = ($this->offset)();
        $today = intdiv($now + $offset, 86400);
        $since = ($today - max(1, min(UsageSummary::RANGE_DAYS, $days)) + 1) * 86400 - $offset;
        $summary = new UsageSummary($this->usage->days(intdiv($since, 3600) * 3600, $offset), $today);
        $facts = ($this->facts)($now);
        $cloud = ($this->cloud)();

        return [
            'summary' => $summary,
            'week' => $summary->week(),
            'facts' => $facts,
            'advice' => new UsageAdvice($facts, $summary->week(), $cloud),
            'cloud' => $cloud,
        ];
    }

    /**
     * The admin API's body (`GET /admin/usage`).
     *
     * @return array<string, mixed>
     * @throws DatabaseError
     */
    public function body(): array
    {
        $read = $this->read();
        $now = ($this->now)();
        $backlog = $this->jobs->backlog(SqlDateTime::fromMilliseconds($now * 1000));
        $oldest = null === $backlog['oldest'] ? null
            : max(0, $now - intdiv(SqlDateTime::toMilliseconds($backlog['oldest']), 1000));

        return [
            'success' => true,
            'mode' => $read['cloud'] ? 'cloud' : 'local',
            'sampleRate' => ($this->rate)(),
            'retentionDays' => UsageSummary::RANGE_DAYS,
            'days' => $read['summary']->points(),
            'families' => $read['summary']->families(),
            'week' => $read['summary']->week(),
            'facts' => $read['facts']->toArray(),
            'queue' => ['due' => $backlog['due'], 'oldestSeconds' => $oldest],
            'storage' => ['audio' => null === $this->audio ? ['recordings' => 0, 'bytes' => 0] : ($this->audio)()],
            'advice' => $read['advice']->items(),
            'memoryShare' => $read['advice']->memoryShare(),
            'thresholds' => [
                'busyRequestsPerDay' => UsageThresholds::BUSY_REQUESTS_PER_DAY,
                'slowRouteMs' => UsageThresholds::SLOW_ROUTE_MS,
                'cronLateSeconds' => UsageThresholds::CRON_LATE_SECONDS,
                'queueBacklog' => UsageThresholds::QUEUE_BACKLOG,
                'callsPerDay' => UsageThresholds::CALLS_PER_DAY,
                'cloudRequestsPerDay' => UsageThresholds::CLOUD_REQUESTS_PER_DAY,
                'cloudRouteMs' => UsageThresholds::CLOUD_ROUTE_MS,
                'memoryWarning' => UsageThresholds::MEMORY_WARNING,
            ],
        ];
    }

    /**
     * N of the sampler from the filter (RequestSampler::RATE_FILTER).
     */
    public static function sampleRate(): int
    {
        return RequestSampler::rate(apply_filters(RequestSampler::RATE_FILTER, RequestSampler::DEFAULT_RATE));
    }
}
