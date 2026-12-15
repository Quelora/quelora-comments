<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification;

use InvalidArgumentException;

/**
 * The only source of the gamification extension's table names (specs/gamification.md §3): the core's TableRegistry
 * knows only the core's tables, and the extension's exist only once it was turned on. SQL never takes a table name
 * from input; the WordPress prefix is the site's, so each site of a network has tables of its own.
 */
final class GamificationTables
{
    public const PROFILES = 'quelora_gamification_profiles';
    public const LEVELS = 'quelora_gamification_levels';
    public const RULES = 'quelora_gamification_rules';
    public const LEDGERS = 'quelora_gamification_ledgers';
    public const QUESTS = 'quelora_gamification_quests';
    public const QUEST_PROGRESSES = 'quelora_gamification_quest_progresses';
    public const SHOP_ITEMS = 'quelora_gamification_shop_items';
    public const INVENTORIES = 'quelora_gamification_inventories';
    public const EVENTS = 'quelora_gamification_events';

    /** Base names, in creation order. */
    private const BASE_NAMES = [
        self::PROFILES,
        self::LEVELS,
        self::RULES,
        self::LEDGERS,
        self::QUESTS,
        self::QUEST_PROGRESSES,
        self::SHOP_ITEMS,
        self::INVENTORIES,
        self::EVENTS,
    ];

    /**
     * @param string $prefix The site's table prefix ($wpdb->prefix).
     */
    public function __construct(private string $prefix)
    {
    }

    /**
     * Full name of one table, from its base name (one of this class's constants).
     *
     * @throws InvalidArgumentException When the base name is not one of the extension's tables.
     */
    public function name(string $base): string
    {
        if (!in_array($base, self::BASE_NAMES, true)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A programming error, never output.
            throw new InvalidArgumentException(sprintf('Unknown table "%s".', $base));
        }

        return $this->prefix . $base;
    }

    /**
     * Full names of every table of the extension for the current site.
     *
     * @return list<string>
     */
    public function all(): array
    {
        return array_map(fn (string $base): string => $this->prefix . $base, self::BASE_NAMES);
    }

    /**
     * Base names of every table of the extension.
     *
     * @return list<string>
     */
    public static function baseNames(): array
    {
        return self::BASE_NAMES;
    }
}
