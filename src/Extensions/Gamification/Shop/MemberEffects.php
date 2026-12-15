<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Shop;

use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\TableAccess;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use wpdb;

/**
 * The effects the core asks about while a member writes (specs/gamification.md §9.2, §9.4), by WordPress user id, as
 * the comment pipeline knows the writer: the comment length bonus of the member's active `CHAR_LIMIT_INCREASE` items
 * (Σ `metadata.value` × quantity) and whether they hold an active `UNLOCK_MEDIA_GIF`. One statement each, joining the
 * core's profile of the account, read with the current shop item (G25).
 */
final class MemberEffects extends TableAccess
{
    /** Active length increases read at most. */
    private const LIMIT = 100;

    public function __construct(wpdb $db, GamificationTables $tables, private TableRegistry $core)
    {
        parent::__construct($db, $tables);
    }

    /**
     * How many characters the member's active length increases add to the comment and reply limits.
     *
     * @throws DatabaseError
     */
    public function lengthBonus(int $wpUserId): int
    {
        $bonus = 0;
        foreach ($this->activeOf($wpUserId, ItemEffect::CHAR_LIMIT_INCREASE, self::LIMIT) as $row) {
            $metadata = json_decode((string) $row['metadata'], true);
            $value = is_array($metadata) && is_numeric($metadata['value'] ?? null) ? (int) $metadata['value'] : 0;
            $bonus += max(0, $value) * max(0, (int) $row['quantity']);
        }

        return $bonus;
    }

    /**
     * Whether the member holds an active GIF unlock.
     *
     * @throws DatabaseError
     */
    public function hasGifUnlock(int $wpUserId): bool
    {
        return [] !== $this->activeOf($wpUserId, ItemEffect::UNLOCK_MEDIA_GIF, 1);
    }

    /**
     * The member's active inventory rows of an effect: quantity and the item's metadata.
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function activeOf(int $wpUserId, string $effect, int $limit): array
    {
        $profiles = $this->core->name(TableRegistry::PROFILES);
        $inventories = $this->table(GamificationTables::INVENTORIES);
        $items = $this->table(GamificationTables::SHOP_ITEMS);
        $wpdb = $this->db;

        return $this->rows(
            $wpdb->prepare(
                'SELECT i.quantity, s.metadata FROM %i c INNER JOIN %i i ON i.profile_id = c._id '
                . 'INNER JOIN %i s ON s._id = i.item_id WHERE c.wp_user_id = %d AND c.isDeleted = 0 '
                . 'AND i.isActive = 1 AND s.effectType = %s LIMIT %d',
                $profiles,
                $inventories,
                $items,
                $wpUserId,
                $effect,
                $limit
            ),
            $inventories
        );
    }
}
