<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Usage;

use Quelora\Comments\Infrastructure\Usage\ExternalSpend;

/**
 * The advice of the Usage tab and of the Site Health checks (specs/usage-capacity.md §5), always in the same order,
 * from the cheapest change to the last resort: a persistent object cache, a real cron instead of WP-Cron on visits,
 * less optional work, and Quelora Cloud. Each item has a status (`good`, `info`, `recommended`, `critical`) and the
 * figures that decided it; the Usage tab and Site Health write the text.
 *
 * Pure: it receives the hosting facts, the last week's figures and the mode.
 */
final class UsageAdvice
{
    public const GOOD = 'good';
    public const INFO = 'info';
    public const RECOMMENDED = 'recommended';
    public const CRITICAL = 'critical';

    /** The items, in their order. */
    public const ITEMS = ['object_cache', 'real_cron', 'optional_work', 'cloud'];

    /**
     * @param HostingFacts       $facts The hosting.
     * @param array<string, int> $week  UsageSummary::week().
     * @param bool               $cloud Whether the site is in cloud mode (Quelora Cloud serves the comments).
     */
    public function __construct(private HostingFacts $facts, private array $week, private bool $cloud)
    {
    }

    /**
     * Every item, in order.
     *
     * @return list<array{id: string, status: string, values: array<string, mixed>}>
     */
    public function items(): array
    {
        return [$this->objectCache(), $this->realCron(), $this->optionalWork(), $this->cloudItem()];
    }

    /**
     * The share of the memory limit the last week's peak reached, from 0; 0 when there is no limit or no measure.
     */
    public function memoryShare(): float
    {
        $limit = $this->facts->memoryLimit;
        if ($limit <= 0) {
            return 0.0;
        }

        return round(($this->week['memoryKb'] ?? 0) * 1024 / $limit, 2);
    }

    /**
     * Whether the plugin's requests are many or slow enough for a persistent object cache to matter.
     */
    public function busy(): bool
    {
        return ($this->week['requestsPerDay'] ?? 0) >= UsageThresholds::BUSY_REQUESTS_PER_DAY
            || ($this->week['timeMs'] ?? 0) >= UsageThresholds::SLOW_ROUTE_MS;
    }

    /**
     * Whether the load passes what ordinary hosting serves well, whatever has been done about it.
     */
    public function heavy(): bool
    {
        return ($this->week['requestsPerDay'] ?? 0) >= UsageThresholds::CLOUD_REQUESTS_PER_DAY
            || ($this->week['timeMs'] ?? 0) >= UsageThresholds::CLOUD_ROUTE_MS
            || $this->memoryShare() >= UsageThresholds::MEMORY_WARNING;
    }

    /**
     * @return array{id: string, status: string, values: array<string, mixed>}
     */
    private function objectCache(): array
    {
        $status = match (true) {
            $this->facts->objectCache => self::GOOD,
            $this->busy() => self::RECOMMENDED,
            default => self::INFO,
        };

        return $this->item('object_cache', $status, [
            'requestsPerDay' => $this->week['requestsPerDay'] ?? 0,
            'timeMs' => $this->week['timeMs'] ?? 0,
            'apcu' => $this->facts->apcu,
        ]);
    }

    /**
     * @return array{id: string, status: string, values: array<string, mixed>}
     */
    private function realCron(): array
    {
        $overdue = $this->facts->cronOverdue ?? 0;
        $late = max($overdue, $this->week['overdue'] ?? 0, $this->week['lateness'] ?? 0)
            >= UsageThresholds::CRON_LATE_SECONDS
            || ($this->week['backlog'] ?? 0) >= UsageThresholds::QUEUE_BACKLOG;
        $status = match (true) {
            $this->facts->cronDisabled && $overdue >= UsageThresholds::CRON_STOPPED_SECONDS => self::CRITICAL,
            true === $this->facts->realCron() && !$late => self::GOOD,
            $late || $this->busy() || $this->facts->cronDisabled => self::RECOMMENDED,
            default => self::INFO,
        };

        return $this->item('real_cron', $status, [
            'cronDisabled' => $this->facts->cronDisabled,
            'overdue' => $overdue,
            'overduePeak' => max($this->week['overdue'] ?? 0, $this->week['lateness'] ?? 0),
            'backlog' => $this->week['backlog'] ?? 0,
        ]);
    }

    /**
     * @return array{id: string, status: string, values: array<string, mixed>}
     */
    private function optionalWork(): array
    {
        $services = [];
        foreach (ExternalSpend::SERVICES as $service) {
            $calls = $this->week['calls.' . $service] ?? 0;
            if ($calls > 0) {
                $services[] = ['service' => $service, 'callsPerDay' => $calls];
            }
        }
        usort($services, static fn (array $a, array $b): int => $b['callsPerDay'] <=> $a['callsPerDay']);
        $calls = $this->week['callsPerDay'] ?? 0;
        $status = match (true) {
            $calls >= UsageThresholds::CALLS_PER_DAY
                || ($this->week['backlog'] ?? 0) >= UsageThresholds::QUEUE_BACKLOG => self::RECOMMENDED,
            default => self::GOOD,
        };

        return $this->item('optional_work', $status, ['callsPerDay' => $calls, 'services' => $services]);
    }

    /**
     * @return array{id: string, status: string, values: array<string, mixed>}
     */
    private function cloudItem(): array
    {
        $prepared = $this->facts->objectCache && true === $this->facts->realCron();
        $status = match (true) {
            $this->cloud => self::GOOD,
            $this->heavy() && $prepared => self::RECOMMENDED,
            default => self::INFO,
        };

        return $this->item('cloud', $status, [
            'cloud' => $this->cloud,
            'heavy' => $this->heavy(),
            'prepared' => $prepared,
            'memoryShare' => $this->memoryShare(),
        ]);
    }

    /**
     * @param array<string, mixed> $values
     * @return array{id: string, status: string, values: array<string, mixed>}
     */
    private function item(string $id, string $status, array $values): array
    {
        return ['id' => $id, 'status' => $status, 'values' => $values];
    }
}
