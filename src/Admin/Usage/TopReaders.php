<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Usage;

use Closure;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Http\Access\BlockList;

/**
 * The Usage tab's "Top readers" (stage 10.4, specs/usage-capacity.md §4.4): the addresses with the most anonymous
 * comment list reads over a window, from the read counts of task 6.9 (decision D140), with whether the block list
 * already covers each. The addresses come from `quelora_rate_events` (kept as long as the read retention, a day by
 * default), never from `quelora_usage`, and only an administrator (`manage_options`) reads them.
 */
final class TopReaders
{
    /** The windows the tab offers, in seconds. */
    public const WINDOWS = ['hour' => 3600, 'day' => 86400, 'week' => 604800];

    /** The window shown first. */
    public const DEFAULT_WINDOW = 'day';

    /** Addresses listed. */
    public const LIMIT = 20;

    /** @var Closure(int, int): list<array{address: string, reads: int, lastMinute: int}> */
    private Closure $top;

    /** @var Closure(): int */
    private Closure $now;

    /** @var Closure(): int */
    private Closure $retention;

    /** @var Closure(): string */
    private Closure $counting;

    /**
     * @param Closure(int, int): list<array{address: string, reads: int, lastMinute: int}> $top
     *        ReadCountRepository::topReaders(since, limit).
     * @param BlockList         $blockList The block list.
     * @param Closure(): int    $now       The current Unix time.
     * @param Closure(): int    $retention Seconds the read counts are kept (RateEventPrune::readRetention()).
     * @param Closure(): string $counting  Where the read counts live (ReadLimiter's mode).
     */
    public function __construct(
        Closure $top,
        private BlockList $blockList,
        Closure $now,
        Closure $retention,
        Closure $counting
    ) {
        $this->top = $top;
        $this->now = $now;
        $this->retention = $retention;
        $this->counting = $counting;
    }

    /**
     * Whether a window name is one of WINDOWS.
     */
    public static function valid(mixed $window): bool
    {
        return is_string($window) && isset(self::WINDOWS[$window]);
    }

    /**
     * The route's body for a window (a valid one: see valid()). A window longer than the retention reads what is
     * kept, and `windows` says which windows the retention covers.
     *
     * @return array{success: true, window: string, since: string, retentionSeconds: int, counting: string,
     *               windows: array<string, bool>, readers: list<array{address: string, reads: int,
     *               lastSeen: string, blocked: bool}>}
     * @throws DatabaseError
     */
    public function body(string $window): array
    {
        $now = ($this->now)();
        $retention = max(0, ($this->retention)());
        $since = $now - min(self::WINDOWS[$window] ?? self::WINDOWS[self::DEFAULT_WINDOW], $retention);
        $readers = [];
        foreach (($this->top)($since, self::LIMIT) as $row) {
            $readers[] = [
                'address' => $row['address'],
                'reads' => $row['reads'],
                'lastSeen' => gmdate('Y-m-d\TH:i:s\Z', $row['lastMinute']),
                'blocked' => $this->blockList->blocks($row['address']),
            ];
        }
        $windows = [];
        foreach (self::WINDOWS as $name => $seconds) {
            $windows[$name] = $seconds <= $retention;
        }

        return [
            'success' => true,
            'window' => $window,
            'since' => gmdate('Y-m-d\TH:i:s\Z', $since),
            'retentionSeconds' => $retention,
            'counting' => ($this->counting)(),
            'windows' => $windows,
            'readers' => $readers,
        ];
    }
}
