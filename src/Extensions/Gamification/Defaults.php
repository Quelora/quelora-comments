<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification;

use Closure;
use Quelora\Comments\Extensions\Gamification\Content\ContentTranslations;
use Quelora\Comments\Extensions\Gamification\Content\DefaultTranslations;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\SearchText;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use wpdb;

/**
 * What the first enable writes (specs/gamification.md §3.12): the settings, the cloud seed's rules of the supported
 * action types and its seven levels. Each part only where nothing is stored, so turning the extension on again never
 * overwrites what the administrator set. No quests and no shop items: those come from the admin and from packs.
 *
 * The level names and the currency ship with their translations in the widget's languages (DefaultTranslations,
 * specs/gamification.md §3.13), every language but the one the base text is in.
 *
 * @phpstan-type Names array{currency: array{name: string, singularName: string, symbol: string}, levels: list<string>,
 *     language: string}
 */
final class Defaults extends TableAccess
{
    /** Rules: [actionType, xpReward, coinReward, dailyLimit], from the cloud's seed. */
    public const RULES = [
        [ActionType::COMMENT_CREATED, 150, 2, 20],
        [ActionType::REPLY_CREATED, 100, 1, 30],
        [ActionType::LIKE_RECEIVED, 50, 0, 0],
        [ActionType::LIKE_GIVEN, 10, 0, 50],
        [ActionType::POST_SHARED, 300, 5, 5],
        [ActionType::USER_MENTIONED, 20, 0, 10],
        [ActionType::STREAK_BONUS, 2500, 50, 1],
    ];

    /** Level thresholds, from the cloud's seed, in the order of the names. */
    public const LEVEL_POINTS = [0, 100_000, 250_000, 500_000, 1_000_000, 3_000_000, 6_000_000];

    /** @var Closure(): Names */
    private Closure $names;

    /**
     * The names come from a closure called only when something is written: the currency (`name`, `singularName`,
     * `symbol`) and the seven level names, in the site's language, and that language's code in the widget.
     *
     * @param GamificationConfig $config The settings.
     * @param Closure(): Names $names
     */
    public function __construct(
        wpdb $db,
        GamificationTables $tables,
        private GamificationConfig $config,
        private ObjectIdGenerator $ids,
        private Clock $clock,
        Closure $names
    ) {
        parent::__construct($db, $tables);
        $this->names = $names;
    }

    /**
     * Writes whatever default is missing.
     *
     * @throws DatabaseError
     */
    public function install(): void
    {
        $now = SqlDateTime::fromMilliseconds($this->clock->milliseconds());
        $rules = $this->isEmpty(GamificationTables::RULES);
        $levels = $this->isEmpty(GamificationTables::LEVELS);
        if ($this->config->exists() && !$rules && !$levels) {
            return;
        }
        $names = ($this->names)();
        $currency = $names['currency'];
        $currency['translations'] = DefaultTranslations::currency($currency['name'], $names['language']);
        $this->config->writeDefaults($this->ids->generate(), $currency, $now);
        if ($rules) {
            $this->insertRules();
        }
        if ($levels) {
            $this->insertLevels($names['levels'], $names['language'], $now);
        }
    }

    /**
     * @throws DatabaseError
     */
    private function insertRules(): void
    {
        $table = $this->table(GamificationTables::RULES);
        $arguments = [$table];
        foreach (self::RULES as [$type, $xp, $coins, $limit]) {
            array_push($arguments, $this->ids->generate(), $type, $xp, $coins, $limit);
        }
        $wpdb = $this->db;
        $this->write(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- five per rule, above.
            $wpdb->prepare(
                'INSERT IGNORE INTO %i (_id, actionType, xpReward, coinReward, dailyLimit, active) VALUES '
                . implode(', ', array_fill(0, count(self::RULES), '(%s, %s, %d, %d, %d, 1)')),
                $arguments
            ),
            $table,
            'insert into'
        );
    }

    /**
     * @param list<string> $names    The level names, lowest first.
     * @param string       $language The language the names are in.
     * @throws DatabaseError
     */
    private function insertLevels(array $names, string $language, string $now): void
    {
        $table = $this->table(GamificationTables::LEVELS);
        $arguments = [$table];
        foreach (self::LEVEL_POINTS as $order => $points) {
            $name = $names[$order] ?? 'Level ' . ($order + 1);
            $translations = ContentTranslations::encode(DefaultTranslations::level($order, $name, $language)) ?? '{}';
            array_push(
                $arguments,
                $this->ids->generate(),
                SearchText::hex($name),
                $points,
                $order,
                $now,
                SearchText::hex($translations)
            );
        }
        $wpdb = $this->db;
        $this->write(
            // wpdb refuses non-ASCII text in a plain query on a table with ASCII columns: the name and the
            // translations travel hex-encoded (SearchText).
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- six per level, above.
            $wpdb->prepare(
                'INSERT IGNORE INTO %i (_id, name, minPoints, sort_order, perks, created_at, translations) VALUES '
                . implode(', ', array_fill(
                    0,
                    count(self::LEVEL_POINTS),
                    "(%s, CONVERT(UNHEX(%s) USING utf8mb4), %d, %d, '{}', %s, CONVERT(UNHEX(%s) USING utf8mb4))"
                )),
                $arguments
            ),
            $table,
            'insert into'
        );
    }

    /**
     * Whether a table has no row.
     *
     * @throws DatabaseError
     */
    private function isEmpty(string $base): bool
    {
        $table = $this->table($base);
        $wpdb = $this->db;

        return null === $this->row($wpdb->prepare('SELECT _id FROM %i LIMIT 1', $table), $table);
    }
}
