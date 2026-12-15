<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Api;

use Quelora\Comments\Extensions\Gamification\Content\ContentTranslations;
use Quelora\Comments\Extensions\Gamification\Engine\Catalog;
use Quelora\Comments\Extensions\Gamification\Engine\GamificationProfile;
use Quelora\Comments\Extensions\Gamification\Engine\ProfileStore;
use Quelora\Comments\Extensions\Gamification\Engine\SiteCalendar;
use Quelora\Comments\Extensions\Gamification\GamificationConfig;
use Quelora\Comments\Extensions\Gamification\Quests\Progress;
use Quelora\Comments\Extensions\Gamification\Quests\ProgressStore;
use Quelora\Comments\Extensions\Gamification\Quests\Quest;
use Quelora\Comments\Extensions\Gamification\Quests\QuestStore;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use stdClass;

/**
 * A member's gamification state, the body of `GET /gamification/me` and the `newState` of a claim
 * (specs/gamification.md §5.2): balance, currency, points, level and the next one with the progress between them,
 * streak and whether it can be claimed, the active quests within their dates with the current period's progress, and
 * the active effects. A member without a gamification profile gets the zero state. Reads only. The texts an
 * administrator wrote (currency names, level names and descriptions, quest titles) are in the member's language when
 * it has a translation (§3.13).
 */
final class MemberState
{
    /** The currency before the settings exist (the first enable writes them, translated). */
    private const CURRENCY = ['name' => 'Coins', 'singularName' => 'Coin', 'symbol' => '🪙'];

    public function __construct(
        private GamificationConfig $config,
        private ProfileStore $profiles,
        private Catalog $catalog,
        private QuestStore $quests,
        private ProgressStore $progress,
        private ActiveEffects $effects,
        private SiteCalendar $calendar
    ) {
    }

    /**
     * The member's state at an instant.
     *
     * @param list<array<string, mixed>>|null $levels   Level rows (Catalog::levelRows()) the caller already read;
     *                                                  null to read them.
     * @param string                          $now      `datetime(3)` UTC.
     * @param string|null                     $language The member's language (§3.13); null for the base texts.
     * @return array<string, mixed>
     * @throws DatabaseError
     */
    public function of(string $profileId, ?array $levels, string $now, ?string $language = null): array
    {
        $levels ??= $this->catalog->levelRows();
        $profile = $this->profiles->find($profileId);
        $currency = $this->currency($language);
        if (null === $profile) {
            return $this->zero($levels, $now, $language);
        }
        [$level, $next] = self::levelsOf($levels, $profile->lifetimePoints);
        $today = $this->calendar->day($now);

        return [
            'isGuest' => false,
            'walletBalance' => $profile->walletBalance,
            'currency' => $currency,
            'lifetimePoints' => $profile->lifetimePoints,
            'monthlyPoints' => $profile->monthlyPointsIn($this->calendar->month($now)),
            'level' => null === $level ? null : Documents::level($level, $language),
            'nextLevel' => null === $next ? null : Documents::level($next, $language),
            'progress' => self::progress($profile->lifetimePoints, $level, $next),
            'streak' => $profile->streak->current,
            'streakClaimable' => $this->catalog->streakBonus()->claimable(
                $profile->streak,
                $today,
                $this->calendar->previousDay($today)
            ),
            'dailyQuests' => $this->quests($profileId, $now, $language),
            'activeEffects' => $this->effects->of($profileId),
        ];
    }

    /**
     * The state of a member who never earned anything, or has no profile at all (§5.2): what a member at 0 points
     * sees, the lowest level, the next one with the progress towards it, and the quests open today with nothing done
     * (D126: the cloud answered no next level and no quests, which the widget read as the top level).
     *
     * @param list<array<string, mixed>>|null $levels   Level rows (Catalog::levelRows()) the caller already read;
     *                                                  null to read them.
     * @param string                          $now      `datetime(3)` UTC.
     * @param string|null                     $language The member's language (§3.13); null for the base texts.
     * @return array<string, mixed>
     * @throws DatabaseError
     */
    public function zero(?array $levels, string $now, ?string $language = null): array
    {
        $levels ??= $this->catalog->levelRows();
        [$level, $next] = self::levelsOf($levels, 0);

        return [
            'isGuest' => false,
            'walletBalance' => 0,
            'currency' => $this->currency($language),
            'lifetimePoints' => 0,
            'monthlyPoints' => 0,
            'level' => null === $level ? null : Documents::level($level, $language),
            'nextLevel' => null === $next ? null : Documents::level($next, $language),
            'progress' => self::progress(0, $level, $next),
            'streak' => 0,
            'streakClaimable' => false,
            'dailyQuests' => $this->quests(null, $now, $language),
            'activeEffects' => new stdClass(),
        ];
    }

    /**
     * The currency of the settings, its names in the reader's language when they are translated (§3.13).
     *
     * @param string|null $language The reader's language; null for the base names.
     * @return array{name: string, singularName: string, symbol: string}
     */
    public function currency(?string $language = null): array
    {
        $stored = $this->config->read()['currency'] ?? null;
        $currency = self::CURRENCY;
        foreach (array_keys($currency) as $field) {
            if (is_array($stored) && is_string($stored[$field] ?? null)) {
                $currency[$field] = $stored[$field];
            }
        }
        $translations = ContentTranslations::read(
            ContentTranslations::CURRENCY,
            is_array($stored) ? ($stored['translations'] ?? null) : null
        );
        foreach (['name', 'singularName'] as $field) {
            $currency[$field] = (string) ContentTranslations::text($translations, $language, $field, $currency[$field]);
        }

        return $currency;
    }

    /**
     * The member's level (the lowest when below every level) and the next one.
     *
     * @param list<array<string, mixed>> $levels Level rows by threshold.
     * @return array{array<string, mixed>|null, array<string, mixed>|null}
     */
    private static function levelsOf(array $levels, int $points): array
    {
        $at = 0;
        foreach ($levels as $index => $row) {
            if ((int) $row['minPoints'] <= $points) {
                $at = $index;
            }
        }

        return [$levels[$at] ?? null, $levels[$at + 1] ?? null];
    }

    /**
     * Percent of the way from the level to the next one, 0–100; 100 at the top level, 0 without levels.
     *
     * @param array<string, mixed>|null $level
     * @param array<string, mixed>|null $next
     */
    private static function progress(int $points, ?array $level, ?array $next): int
    {
        if (null === $level) {
            return 0;
        }
        if (null === $next) {
            return 100;
        }
        $from = (int) $level['minPoints'];
        $span = (int) $next['minPoints'] - $from;
        if ($span <= 0) {
            return 100;
        }

        return max(0, min(100, (int) floor(($points - $from) / $span * 100)));
    }

    /**
     * The active quests open now, by order, each with the current period's progress (§5.2 `dailyQuests`).
     *
     * @param string      $now      `datetime(3)` UTC.
     * @param string|null $language The reader's language; null for the base titles.
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function quests(?string $profileId, string $now, ?string $language): array
    {
        $open = array_values(array_filter(
            $this->quests->active(),
            static fn (Quest $quest): bool => $quest->isOpenAt($now)
        ));
        if ([] === $open) {
            return [];
        }
        $periods = [$this->calendar->day($now), $this->calendar->week($now), Quest::LIFETIME];
        $rows = [];
        // A member without a profile has done nothing yet: every quest at zero.
        foreach (null === $profileId ? [] : $this->progress->inPeriods($profileId, $periods) as $row) {
            $rows[$row->questId . '|' . $row->periodId] = $row;
        }

        return array_map(function (Quest $quest) use ($rows, $now, $language): array {
            $row = $rows[$quest->id . '|' . $quest->period($this->calendar, $now)] ?? null;
            $count = $row instanceof Progress ? max(0, $row->count) : 0;
            if ($row instanceof Progress && $row->claimed) {
                $status = 'completed';
            } else {
                $status = $count >= $quest->target ? 'claimable' : 'active';
            }

            return [
                'id' => $quest->id,
                'title' => $quest->titleIn($language),
                'icon' => $quest->icon,
                'target' => $quest->target,
                'progress' => $count,
                // The cloud's choice (G13): the coins when the quest pays any, else the XP.
                'reward' => 0 !== $quest->rewardCoins ? $quest->rewardCoins : $quest->rewardXp,
                // Additive: both rewards, which the community widget shows (specs/gamification.md §5.2, §8.3).
                'rewardCoins' => $quest->rewardCoins,
                'rewardXp' => $quest->rewardXp,
                'status' => $status,
            ];
        }, $open);
    }
}
