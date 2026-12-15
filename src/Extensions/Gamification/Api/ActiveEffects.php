<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Api;

use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\Shop\ItemEffect;
use Quelora\Comments\Extensions\Gamification\TableAccess;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use stdClass;

/**
 * The effects of a member's active inventory rows (specs/gamification.md §5.2 `activeEffects`, §9), read with the
 * current shop item (G25): `CHAR_LIMIT_INCREASE` adds up `metadata.value` × quantity over its rows; every other
 * supported effect answers its item's metadata, or `true` when that is empty. Effects the extension does not
 * support (`POST_BOOST`, `GHOST_MODE`) are left out.
 */
final class ActiveEffects extends TableAccess
{
    /** Effects that act on something locally (§9). */
    public const SUPPORTED = ItemEffect::SUPPORTED;

    /** Active rows read at most: one per effect after an equip, a few stacked length increases. */
    private const LIMIT = 100;

    /**
     * The member's active effects, as a JSON object (empty: `{}`).
     *
     * @throws DatabaseError
     */
    public function of(string $profileId): stdClass
    {
        $inventories = $this->table(GamificationTables::INVENTORIES);
        $items = $this->table(GamificationTables::SHOP_ITEMS);
        $wpdb = $this->db;
        $rows = $this->rows(
            $wpdb->prepare(
                'SELECT i.quantity, s.effectType, s.metadata FROM %i i INNER JOIN %i s ON s._id = i.item_id '
                . 'WHERE i.profile_id = %s AND i.isActive = 1 ORDER BY i.created_at, i._id LIMIT %d',
                $inventories,
                $items,
                $profileId,
                self::LIMIT
            ),
            $inventories
        );
        $effects = new stdClass();
        foreach ($rows as $row) {
            $effect = (string) $row['effectType'];
            if (!in_array($effect, self::SUPPORTED, true)) {
                continue;
            }
            $metadata = json_decode((string) $row['metadata']);
            $metadata = $metadata instanceof stdClass ? $metadata : new stdClass();
            if ('CHAR_LIMIT_INCREASE' === $effect) {
                $value = is_numeric($metadata->value ?? null) ? (int) $metadata->value : 0;
                $sum = isset($effects->$effect) ? (int) $effects->$effect->value : 0;
                $effects->$effect = (object) ['value' => $sum + $value * (int) $row['quantity']];
                continue;
            }
            $effects->$effect = [] === get_object_vars($metadata) ? true : $metadata;
        }

        return $effects;
    }
}
