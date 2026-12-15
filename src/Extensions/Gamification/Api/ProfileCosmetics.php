<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Api;

use Closure;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\Shop\ItemEffect;
use Quelora\Comments\Extensions\Gamification\TableAccess;
use Quelora\Comments\Extensions\ProfileDecorator;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use wpdb;

/**
 * Frames, level names and name colors in the profile objects of threads, written comments and profiles
 * (specs/gamification.md §8.4), through the core's profile decorator (§11.1 item 6), after the thread and profile
 * caches:
 *
 * - `avatarFrameUrl`: the equipped frame's image, else the member's level's frame, else null; `avatarFrameType` the
 *   frame's shape (`CIRCULAR` for a level frame), null without a frame;
 * - `levelName` and `levelOrder`: the member's level (`currentLevel`, which the tick and the relevel job keep);
 * - `nameColor`: the `#RRGGBB` of an active `NICKNAME_COLOR` item, left out without one (§9.3).
 *
 * One statement per response for the distinct profiles of the page; with a persistent object cache, each profile's
 * fields are cached a minute per profile version, which equip and unequip bump. A member who never earned anything
 * keeps the core's values (null).
 */
final class ProfileCosmetics extends TableAccess implements ProfileDecorator
{
    /** Seconds a profile's fields are cached (§8.4). */
    public const TTL = 60;

    /** A name color the widget accepts (WG3). */
    private const COLOR = '/^#[0-9A-Fa-f]{6}$/D';

    /** @var Closure(): CacheService */
    private Closure $cache;

    /**
     * @param Closure(): CacheService $cache A cache service for one response (the decorator outlives requests in
     *                                       the tests, its memo must not).
     */
    public function __construct(wpdb $db, GamificationTables $tables, Closure $cache)
    {
        parent::__construct($db, $tables);
        $this->cache = $cache;
    }

    /**
     * {@inheritDoc}
     *
     * @throws DatabaseError
     */
    public function decorate(array $profileIds): array
    {
        $fields = ($this->cache)()->rememberEach(
            $profileIds,
            static fn (string $id): string => 'gamification:cosmetics:' . $id,
            static fn (string $id): array => [CacheService::profile($id)],
            self::TTL,
            fn (array $missing): array => $this->read($missing)
        );

        return array_filter($fields, static fn (array $set): bool => [] !== $set);
    }

    /**
     * The fields of these profiles, in one statement; `[]` for a profile without a gamification row.
     *
     * @param list<string> $profileIds
     * @return array<string, array<string, mixed>>
     * @throws DatabaseError
     */
    private function read(array $profileIds): array
    {
        $profiles = $this->table(GamificationTables::PROFILES);
        $levels = $this->table(GamificationTables::LEVELS);
        $inventories = $this->table(GamificationTables::INVENTORIES);
        $items = $this->table(GamificationTables::SHOP_ITEMS);
        $wpdb = $this->db;
        $rows = $this->rows(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one per profile.
            $wpdb->prepare(
                'SELECT p.profile_id, p.equippedFrame_assetUrl, p.equippedFrame_shape, l.name AS level_name, '
                . 'l.sort_order AS level_order, l.avatarFrameUrl AS level_frame, '
                . '(SELECT s.metadata FROM %i i INNER JOIN %i s ON s._id = i.item_id '
                . 'WHERE i.profile_id = p.profile_id AND i.isActive = 1 AND s.effectType = %s '
                . 'ORDER BY i.created_at DESC, i._id DESC LIMIT 1) AS name_color '
                . 'FROM %i p LEFT JOIN %i l ON l._id = p.currentLevel WHERE p.profile_id IN ('
                . implode(', ', array_fill(0, count($profileIds), '%s')) . ')',
                $inventories,
                $items,
                ItemEffect::NICKNAME_COLOR,
                $profiles,
                $levels,
                ...$profileIds
            ),
            $profiles
        );
        $fields = array_fill_keys($profileIds, []);
        foreach ($rows as $row) {
            $fields[(string) $row['profile_id']] = self::fieldsOf($row);
        }

        return $fields;
    }

    /**
     * One profile's fields.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function fieldsOf(array $row): array
    {
        $equipped = $row['equippedFrame_assetUrl'] ?? null;
        $levelFrame = $row['level_frame'] ?? null;
        if (is_string($equipped) && '' !== $equipped) {
            $frame = $equipped;
            $shape = 'SQUARED' === $row['equippedFrame_shape'] ? 'SQUARED' : 'CIRCULAR';
        } elseif (is_string($levelFrame) && '' !== $levelFrame) {
            $frame = $levelFrame;
            $shape = 'CIRCULAR';
        } else {
            $frame = null;
            $shape = null;
        }
        $fields = [
            'avatarFrameUrl' => $frame,
            'avatarFrameType' => $shape,
            'levelName' => null === $row['level_name'] ? null : (string) $row['level_name'],
            'levelOrder' => null === $row['level_order'] ? null : (int) $row['level_order'],
        ];
        $metadata = is_string($row['name_color'] ?? null) ? json_decode($row['name_color'], true) : null;
        $color = is_array($metadata) ? ($metadata['value'] ?? null) : null;
        if (is_string($color) && 1 === preg_match(self::COLOR, $color)) {
            $fields['nameColor'] = $color;
        }

        return $fields;
    }
}
