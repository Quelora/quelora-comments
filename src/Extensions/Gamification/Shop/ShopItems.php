<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Shop;

use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\TableAccess;
use Quelora\Comments\Infrastructure\Database\DatabaseError;

/**
 * `quelora_gamification_shop_items` (specs/gamification.md §3.9): what the shop sells and the administrator edits.
 * Rows come back as stored; Documents shapes them.
 */
final class ShopItems extends TableAccess
{
    /** Items read at most: a pack holds up to 5,000 (§7.2). */
    public const LIMIT = 5000;

    /**
     * What the shop lists (§5.6): active items of a supported effect, by order then price; the GIF unlock only while
     * the site requires it (§9.4).
     *
     * @param bool $gifUnlock Whether `UNLOCK_MEDIA_GIF` items are sold.
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    public function listed(bool $gifUnlock): array
    {
        $effects = array_values(array_filter(
            ItemEffect::SUPPORTED,
            static fn (string $effect): bool => $gifUnlock || ItemEffect::UNLOCK_MEDIA_GIF !== $effect
        ));
        $table = $this->table(GamificationTables::SHOP_ITEMS);
        $wpdb = $this->db;

        return $this->rows(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one per effect.
            $wpdb->prepare(
                'SELECT * FROM %i WHERE active = 1 AND effectType IN ('
                . implode(', ', array_fill(0, count($effects), '%s'))
                . ') ORDER BY sort_order, priceCoins, _id LIMIT %d',
                $table,
                ...[...$effects, self::LIMIT]
            ),
            $table
        );
    }

    /**
     * Every item, active or not, by order (§6.11).
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    public function all(): array
    {
        $table = $this->table(GamificationTables::SHOP_ITEMS);
        $wpdb = $this->db;

        return $this->rows(
            $wpdb->prepare('SELECT * FROM %i ORDER BY sort_order, created_at, _id LIMIT %d', $table, self::LIMIT),
            $table
        );
    }

    /**
     * An item; null when there is none.
     *
     * @return array<string, mixed>|null
     * @throws DatabaseError
     */
    public function find(string $id): ?array
    {
        $table = $this->table(GamificationTables::SHOP_ITEMS);
        $wpdb = $this->db;

        return $this->row($wpdb->prepare('SELECT * FROM %i WHERE _id = %s', $table, $id), $table);
    }

    /**
     * The oldest item with exactly this name (a pack's upsert key, §7.4); null when there is none. The column's
     * collation ignores case, the match does not, as the cloud's.
     *
     * @return array<string, mixed>|null
     * @throws DatabaseError
     */
    public function findByName(string $name): ?array
    {
        $table = $this->table(GamificationTables::SHOP_ITEMS);
        $wpdb = $this->db;
        $rows = $this->rows(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE name = %s ORDER BY created_at, _id LIMIT %d',
                $table,
                $name,
                self::LIMIT
            ),
            $table
        );
        foreach ($rows as $row) {
            if ($name === (string) $row['name']) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Every image path an item's metadata, a level or a worn frame names (§7.5), as keys: what an import's collection
     * keeps. Inventory copies do not count (G25). Null when a read reached its limit: nothing may then be collected.
     *
     * @return array<string, true>|null
     * @throws DatabaseError
     */
    public function referencedImages(): ?array
    {
        $wpdb = $this->db;
        $items = $this->table(GamificationTables::SHOP_ITEMS);
        $levels = $this->table(GamificationTables::LEVELS);
        $profiles = $this->table(GamificationTables::PROFILES);
        $limit = self::LIMIT * 10;
        $reads = [
            [
                $wpdb->prepare(
                    'SELECT metadata AS path FROM %i WHERE metadata LIKE %s LIMIT %d',
                    $items,
                    '%gamification%',
                    $limit
                ),
                $items,
            ],
            [
                $wpdb->prepare(
                    'SELECT DISTINCT avatarFrameUrl AS path FROM %i WHERE avatarFrameUrl IS NOT NULL LIMIT %d',
                    $levels,
                    $limit
                ),
                $levels,
            ],
            [
                $wpdb->prepare(
                    'SELECT DISTINCT equippedFrame_assetUrl AS path FROM %i WHERE equippedFrame_assetUrl IS NOT NULL '
                    . 'LIMIT %d',
                    $profiles,
                    $limit
                ),
                $profiles,
            ],
        ];
        $paths = [];
        foreach ($reads as [$query, $table]) {
            $rows = $this->rows($query, $table);
            if (count($rows) >= $limit) {
                return null;
            }
            foreach ($rows as $row) {
                // Inside metadata the JSON may escape the slashes (`\/gamification\/…`).
                $text = str_replace('\\/', '/', (string) $row['path']);
                if (preg_match_all('#/gamification/[0-9a-f]{32}\.(?:png|gif|webp|jpe?g)#', $text, $found) > 0) {
                    foreach ($found[0] as $path) {
                        $paths[$path] = true;
                    }
                }
            }
        }

        return $paths;
    }

    /**
     * Stores a new item.
     *
     * @param array<string, string|int|float|bool|null> $values Columns.
     * @throws DatabaseError
     */
    public function insert(array $values): void
    {
        $this->insertRow(GamificationTables::SHOP_ITEMS, $values);
    }

    /**
     * Changes an item.
     *
     * @param array<string, string|int|float|bool|null> $values Columns.
     * @throws DatabaseError
     */
    public function update(string $id, array $values): void
    {
        $this->updateRow(GamificationTables::SHOP_ITEMS, $id, $values);
    }

    /**
     * Deletes an item; whether it existed.
     *
     * @throws DatabaseError
     */
    public function delete(string $id): bool
    {
        $table = $this->table(GamificationTables::SHOP_ITEMS);
        $wpdb = $this->db;

        return 1 === $this->write($wpdb->prepare('DELETE FROM %i WHERE _id = %s', $table, $id), $table, 'delete from');
    }

    /**
     * Whether some member owns the item.
     *
     * @throws DatabaseError
     */
    public function isOwned(string $id): bool
    {
        $table = $this->table(GamificationTables::INVENTORIES);
        $wpdb = $this->db;

        return null !== $this->row(
            $wpdb->prepare('SELECT _id FROM %i WHERE item_id = %s LIMIT 1', $table, $id),
            $table
        );
    }

    /**
     * The order of a new item: after the last one.
     *
     * @throws DatabaseError
     */
    public function nextOrder(): int
    {
        $table = $this->table(GamificationTables::SHOP_ITEMS);
        $wpdb = $this->db;
        $row = $this->row(
            $wpdb->prepare('SELECT COALESCE(MAX(sort_order), -1) AS last_order FROM %i', $table),
            $table
        );

        return (int) ($row['last_order'] ?? -1) + 1;
    }

    /**
     * Gives the members who wear a frame item its current image and shape (§6.11, G25).
     *
     * @return int The members changed.
     * @throws DatabaseError
     */
    public function dressWearers(string $itemId, string $assetUrl, string $shape): int
    {
        $profiles = $this->table(GamificationTables::PROFILES);
        $inventories = $this->table(GamificationTables::INVENTORIES);
        $wpdb = $this->db;

        return $this->write(
            $wpdb->prepare(
                'UPDATE %i p INNER JOIN %i i ON i.profile_id = p.profile_id SET p.equippedFrame_assetUrl = %s, '
                . 'p.equippedFrame_shape = %s WHERE i.item_id = %s AND i.isActive = 1',
                $profiles,
                $inventories,
                $assetUrl,
                $shape,
                $itemId
            ),
            $profiles,
            'update'
        );
    }

    /**
     * The paths among these that no item, level or equipped frame names any more (§7.5). The copies of item metadata
     * in inventory rows do not count: reads use the current item (G25).
     *
     * @param list<string> $paths Image paths (`/gamification/<file>`).
     * @return list<string>
     * @throws DatabaseError
     */
    public function unreferenced(array $paths): array
    {
        $wpdb = $this->db;
        $items = $this->table(GamificationTables::SHOP_ITEMS);
        $levels = $this->table(GamificationTables::LEVELS);
        $profiles = $this->table(GamificationTables::PROFILES);
        $free = [];
        foreach (array_unique($paths) as $path) {
            // The path as JSON writes it inside metadata (`\/gamification\/…`), and as it is.
            $like = '%' . $wpdb->esc_like(trim((string) wp_json_encode($path), '"')) . '%';
            $plain = '%' . $wpdb->esc_like($path) . '%';
            $used = $this->row(
                $wpdb->prepare(
                    'SELECT (SELECT COUNT(*) FROM %i WHERE metadata LIKE %s OR metadata LIKE %s) '
                    . '+ (SELECT COUNT(*) FROM %i WHERE avatarFrameUrl = %s) '
                    . '+ (SELECT COUNT(*) FROM %i WHERE equippedFrame_assetUrl = %s) AS uses',
                    $items,
                    $like,
                    $plain,
                    $levels,
                    $path,
                    $profiles,
                    $path
                ),
                $items
            );
            if (0 === (int) ($used['uses'] ?? 1)) {
                $free[] = $path;
            }
        }

        return $free;
    }
}
