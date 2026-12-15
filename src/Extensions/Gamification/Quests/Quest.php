<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Quests;

use Quelora\Comments\Extensions\Gamification\Content\ContentTranslations;
use Quelora\Comments\Extensions\Gamification\Engine\SiteCalendar;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;

/**
 * A quest, `quelora_gamification_quests` (specs/gamification.md §3.7, §4.7): N actions of one type in a period (a
 * site day, an ISO week, or once), paid when the member claims it. An INFINITE quest can be completed again and
 * again; the others once per period.
 *
 * @immutable
 */
final class Quest
{
    public const DAILY = 'DAILY';
    public const WEEKLY = 'WEEKLY';
    public const ONETIME = 'ONETIME';
    public const INFINITE = 'INFINITE';

    /** The period of ONETIME and INFINITE quests. */
    public const LIFETIME = 'LIFETIME';

    /**
     * @param string      $id          `_id`.
     * @param string      $title       Its title, shown to members.
     * @param string      $icon        A Material Symbols ligature name.
     * @param string      $frequency   One of the frequency constants.
     * @param bool        $active      Whether it counts and can be claimed.
     * @param string|null $startDate   `datetime(3)` UTC; null for no start.
     * @param string|null $endDate     `datetime(3)` UTC; null for no end.
     * @param string      $actionType  The action type it counts (`criteria.actionType`).
     * @param int         $target      Actions needed (`criteria.targetCount`), the current value (G12).
     * @param int         $rewardXp    XP paid by a claim.
     * @param int         $rewardCoins Coins paid by a claim.
     * @param array<string, string> $titles The title in other languages (specs/gamification.md §3.13), by
     *                                      language.
     */
    public function __construct(
        public string $id,
        public string $title,
        public string $icon,
        public string $frequency,
        public bool $active,
        public ?string $startDate,
        public ?string $endDate,
        public string $actionType,
        public int $target,
        public int $rewardXp,
        public int $rewardCoins,
        public array $titles = []
    ) {
    }

    /**
     * The title a reader of a language sees: its translation, else the base title.
     *
     * @param string|null $language Null for the base title.
     */
    public function titleIn(?string $language): string
    {
        return null === $language ? $this->title : ($this->titles[$language] ?? $this->title);
    }

    /**
     * The period an instant falls in for this quest (§4.7): the site day for DAILY, the ISO week for WEEKLY,
     * LIFETIME for ONETIME and INFINITE (and for a frequency it does not know: one period, never more).
     *
     * @param string $at `datetime(3)` UTC.
     */
    public function period(SiteCalendar $calendar, string $at): string
    {
        if (self::DAILY === $this->frequency) {
            return $calendar->day($at);
        }
        if (self::WEEKLY === $this->frequency) {
            return $calendar->week($at);
        }

        return self::LIFETIME;
    }

    /**
     * Whether it is active and the instant is within its dates, when it has them (the cloud ignored them, G12).
     *
     * @param string $at `datetime(3)` UTC.
     */
    public function isOpenAt(string $at): bool
    {
        if (!$this->active) {
            return false;
        }
        $time = SqlDateTime::toMilliseconds($at);
        if (null !== $this->startDate && $time < SqlDateTime::toMilliseconds($this->startDate)) {
            return false;
        }

        return null === $this->endDate || $time <= SqlDateTime::toMilliseconds($this->endDate);
    }

    /**
     * Whether a grant of this action type at this instant counts for it.
     *
     * @param string $at `datetime(3)` UTC.
     */
    public function counts(string $actionType, string $at): bool
    {
        return $actionType === $this->actionType && $this->isOpenAt($at);
    }

    /**
     * Whether claiming it leaves it open for the next completion (INFINITE) instead of closing its period.
     */
    public function repeats(): bool
    {
        return self::INFINITE === $this->frequency;
    }

    /**
     * Whether a period id is the current one at an instant, whatever the quest's frequency: LIFETIME always is, a
     * day or a week when the instant falls in it. A revoke takes back a count only from a current period (§4.3).
     *
     * @param string $at `datetime(3)` UTC.
     */
    public static function isCurrent(string $periodId, SiteCalendar $calendar, string $at): bool
    {
        return self::LIFETIME === $periodId || $calendar->day($at) === $periodId || $calendar->week($at) === $periodId;
    }

    /**
     * A row read back.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $date = static fn (string $column): ?string => null === ($row[$column] ?? null) ? null : (string) $row[$column];

        return new self(
            (string) $row['_id'],
            (string) $row['title'],
            (string) $row['icon'],
            (string) $row['frequency'],
            1 === (int) $row['active'],
            $date('startDate'),
            $date('endDate'),
            (string) $row['criteria_actionType'],
            (int) $row['criteria_targetCount'],
            (int) $row['rewards_xp'],
            (int) $row['rewards_coins'],
            array_filter(array_map(
                static fn (array $texts): ?string => $texts['title'] ?? null,
                ContentTranslations::read(ContentTranslations::QUEST, $row['translations'] ?? null)
            ))
        );
    }
}
