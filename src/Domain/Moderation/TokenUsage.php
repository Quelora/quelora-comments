<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * The tokens the language model providers used, per UTC day, provider, model and task, for the moderation analytics
 * (specs/admin-api.md T4) and the token usage counter of specs/services.md §24, which replaces the original's Redis
 * hash and `TokenUsageStats` rollup.
 *
 * §24 counts per month and per `provider:model` only; T4 answers a daily series and a breakdown by task within a
 * date range, so the counter is kept per day and task. It is one option (not autoloaded) holding the last
 * RETENTION_DAYS days, so it stays small and the T4 range (at most a year, StatsRange) is always covered:
 * `{"YYYY-MM-DD": {"<provider>\t<model>\t<task>": [prompt, completion, total, calls]}}`. Concurrent calls may lose
 * an increment (read-modify-write), which §24 accepts for an estimate.
 *
 * The language model moderation (ModerationAnalysis) calls record() after each request whose usage it knows.
 */
final class TokenUsage
{
    /** Days kept: more than the longest statistics range. */
    public const RETENTION_DAYS = 400;

    /** The task of comment moderation (the original's `taskType: 'moderation'`). */
    public const TASK_MODERATION = 'moderation';

    private const DAY_MS = 86_400_000;

    private const SEPARATOR = "\t";

    /**
     * @param OptionStore $options The site's options.
     * @param Clock       $clock   Time source of the day.
     */
    public function __construct(private OptionStore $options, private Clock $clock)
    {
    }

    /**
     * Counts one provider request. Requests that report no tokens are not counted, as in the original.
     */
    public function record(
        string $provider,
        string $model,
        string $taskType,
        int $promptTokens,
        int $completionTokens,
        int $totalTokens
    ): void {
        if ($totalTokens <= 0) {
            return;
        }
        $now = $this->clock->milliseconds();
        $today = self::day($now);
        $oldest = self::day($now - (self::RETENTION_DAYS - 1) * self::DAY_MS);
        $days = array_filter(
            $this->days(),
            static fn (string $day): bool => $day >= $oldest,
            ARRAY_FILTER_USE_KEY
        );
        $key = implode(self::SEPARATOR, [$provider, $model, $taskType]);
        $counts = $days[$today][$key] ?? [0, 0, 0, 0];
        $days[$today][$key] = [
            $counts[0] + max(0, $promptTokens),
            $counts[1] + max(0, $completionTokens),
            $counts[2] + $totalTokens,
            $counts[3] + 1,
        ];
        ksort($days, SORT_STRING);
        $this->options->set(OptionNames::TOKEN_USAGE, $days, false);
    }

    /**
     * The usage of the UTC days `$firstDay` to `$lastDay` (inclusive, `YYYY-MM-DD`), optionally of one provider or
     * one task, in the shape of T4: totals (with the original's `_id: null` only when something was counted), the
     * series per day ascending, and the totals per provider and per task, largest first.
     *
     * @param string|null $provider A provider name, or null for all.
     * @param string|null $taskType A task, or null for all.
     * @return array{totals: array<string, int|null>, timeSeries: list<array{date: string, totalTokens: int,
     *               promptTokens: int, completionTokens: int}>, byProvider: list<array{_id: string,
     *               totalTokens: int}>, byTask: list<array{_id: string, totalTokens: int}>}
     */
    public function usage(string $firstDay, string $lastDay, ?string $provider, ?string $taskType): array
    {
        $totals = ['totalTokens' => 0, 'promptTokens' => 0, 'completionTokens' => 0];
        $series = [];
        $byProvider = [];
        $byTask = [];
        $counted = false;
        foreach ($this->days() as $day => $entries) {
            if ($day < $firstDay || $day > $lastDay) {
                continue;
            }
            foreach ($entries as $key => $counts) {
                $parts = explode(self::SEPARATOR, (string) $key);
                if (3 !== count($parts) || !is_array($counts) || 4 !== count($counts)) {
                    continue;
                }
                [$entryProvider, , $entryTask] = $parts;
                $otherProvider = null !== $provider && $provider !== $entryProvider;
                if ($otherProvider || (null !== $taskType && $taskType !== $entryTask)) {
                    continue;
                }
                [$prompt, $completion, $total] = array_map('intval', array_values($counts));
                $counted = true;
                $totals['totalTokens'] += $total;
                $totals['promptTokens'] += $prompt;
                $totals['completionTokens'] += $completion;
                $series[$day] ??= ['date' => $day, 'totalTokens' => 0, 'promptTokens' => 0, 'completionTokens' => 0];
                $series[$day]['totalTokens'] += $total;
                $series[$day]['promptTokens'] += $prompt;
                $series[$day]['completionTokens'] += $completion;
                $byProvider[$entryProvider] = ($byProvider[$entryProvider] ?? 0) + $total;
                $byTask[$entryTask] = ($byTask[$entryTask] ?? 0) + $total;
            }
        }
        ksort($series, SORT_STRING);

        return [
            'totals' => ($counted ? ['_id' => null] : []) + $totals,
            'timeSeries' => array_values($series),
            'byProvider' => self::ranked($byProvider),
            'byTask' => self::ranked($byTask),
        ];
    }

    /**
     * The stored days; anything malformed reads as nothing.
     *
     * @return array<string, array<string, mixed>>
     */
    private function days(): array
    {
        $stored = $this->options->get(OptionNames::TOKEN_USAGE, []);
        if (!is_array($stored)) {
            return [];
        }
        $days = [];
        foreach ($stored as $day => $entries) {
            if (1 === preg_match('/^\d{4}-\d{2}-\d{2}$/D', (string) $day) && is_array($entries)) {
                $days[(string) $day] = $entries;
            }
        }

        return $days;
    }

    /**
     * `[{_id, totalTokens}]`, largest first, then by name.
     *
     * @param array<string, int> $totals
     * @return list<array{_id: string, totalTokens: int}>
     */
    private static function ranked(array $totals): array
    {
        $rows = [];
        foreach ($totals as $id => $total) {
            $rows[] = ['_id' => (string) $id, 'totalTokens' => $total];
        }
        usort(
            $rows,
            static fn (array $a, array $b): int => [$b['totalTokens'], $a['_id']] <=> [$a['totalTokens'], $b['_id']]
        );

        return $rows;
    }

    /**
     * The UTC day of an instant.
     */
    private static function day(int $milliseconds): string
    {
        return gmdate('Y-m-d', (int) floor($milliseconds / 1000));
    }
}
