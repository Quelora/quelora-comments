<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Engine;

use Closure;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Id\ObjectId;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;

/**
 * The `gamification-relevel` job (specs/gamification.md §4.6): after a level is created, edited or deleted, it sets
 * every member's `currentLevel` from their XP again, in pages of 1,000 by `_id`, without ledger rows (the cloud left
 * members on deleted levels, G35). It runs pages until the runner's budget is spent and queues its own continuation
 * from the last `_id`. Nothing in cloud mode.
 *
 * One run is open at a time (queue()): a run that waits reads the levels when it starts, so the changes made before
 * cover it; a run already going carries the levels it started with (`levels`, a fingerprint) to its continuations,
 * and when its last page is done and the levels changed meanwhile, it queues a new run from the start. The members
 * it passed before the change are then set again. A change that lands between that last check and the run's end
 * waits for the next level change or the member's next points; the reads take the level from the XP meanwhile
 * (decision D120, item 5).
 */
final class RelevelJob implements JobHandler
{
    public const TYPE = 'gamification-relevel';

    /** Profiles per page. */
    public const PAGE = 1000;

    /** @var Closure(): bool */
    private Closure $cloud;

    /**
     * @param Closure(): bool $cloud Whether the site is in cloud mode.
     */
    public function __construct(
        private ProfileStore $profiles,
        private Catalog $catalog,
        private JobQueue $queue,
        Closure $cloud,
        private int $page = self::PAGE
    ) {
        $this->cloud = $cloud;
    }

    /**
     * Queues a run from the first profile, unless a run is open: the levels changed. Each level change used to queue
     * a run of its own, so editing ten levels walked every profile ten times.
     *
     * @throws DatabaseError
     * @throws UnknownJobType When the extension is off (the job type is not registered).
     */
    public function queue(): void
    {
        $this->queue->enqueueOnce(self::TYPE, []);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DatabaseError
     */
    public function handle(array $payload, Deadline $deadline): void
    {
        if (($this->cloud)()) {
            return;
        }
        $after = $payload['after'] ?? '';
        $after = is_string($after) && ObjectId::isValid($after) ? $after : '';
        $ladder = $this->catalog->ladder();
        $started = $payload['levels'] ?? null;
        $started = is_string($started) ? $started : self::fingerprint($ladder);
        do {
            $rows = $this->profiles->levelsAfter($after, $this->page);
            $this->relevel($rows, $ladder);
            $last = end($rows);
            $after = false === $last ? $after : $last['id'];
            $more = count($rows) === $this->page;
        } while ($more && !$deadline->passed());
        if ($more) {
            $this->queue->enqueue(self::TYPE, ['after' => $after, 'levels' => $started]);
        } elseif (self::fingerprint($this->catalog->ladder()) !== $started) {
            $this->queue->enqueue(self::TYPE, []);
        }
    }

    /**
     * What identifies a set of levels: each level's id and threshold.
     */
    private static function fingerprint(LevelLadder $ladder): string
    {
        $parts = array_map(static fn (Level $level): string => $level->id . ':' . $level->minPoints, $ladder->all());

        return md5(implode(';', $parts));
    }

    /**
     * Sets the level of the rows of one page whose stored level is not the one their XP reaches.
     *
     * @param list<array{id: string, points: int, level: string|null}> $rows
     * @throws DatabaseError
     */
    private function relevel(array $rows, LevelLadder $ladder): void
    {
        $levels = $ladder->all();
        $byLevel = [];
        foreach ($rows as $row) {
            $level = $ladder->levelFor($row['points']);
            if ($level?->id !== $row['level']) {
                $byLevel[$level->id ?? ''][] = $row['id'];
            }
        }
        foreach ($byLevel as $levelId => $ids) {
            $levelId = (string) $levelId;
            // The XP range of the level, so a row a tick moved meanwhile keeps the tick's level.
            $min = PHP_INT_MIN;
            $below = $levels[0]->minPoints ?? null;
            foreach ($levels as $index => $level) {
                if ($level->id === $levelId) {
                    $min = $level->minPoints;
                    $below = isset($levels[$index + 1]) ? $levels[$index + 1]->minPoints : null;
                }
            }
            $this->profiles->setLevel($ids, '' === $levelId ? null : $levelId, $min, $below);
        }
    }
}
