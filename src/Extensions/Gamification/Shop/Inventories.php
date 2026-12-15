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
 * `quelora_gamification_inventories` (specs/gamification.md §3.10): what each member owns, one row per member and
 * item (`UNIQUE KEY profile_item`, G34), with its quantity and whether it is active (equipped). The store's writes
 * run under the member's gamification row lock (Store), so these statements never race each other for one member.
 */
final class Inventories extends TableAccess
{
    /** Rows of one member read at most. */
    public const LIMIT = 5000;

    /**
     * A member's rows with their items, oldest first (§5.7): each row's columns, and the item's as `item` (null when
     * the item is gone, which the store's delete rule prevents).
     *
     * @return list<array{row: array<string, mixed>, item: array<string, mixed>|null}>
     * @throws DatabaseError
     */
    public function ofMember(string $profileId): array
    {
        $inventories = $this->table(GamificationTables::INVENTORIES);
        $wpdb = $this->db;
        $rows = $this->rows(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE profile_id = %s ORDER BY created_at, _id LIMIT %d',
                $inventories,
                $profileId,
                self::LIMIT
            ),
            $inventories
        );

        return $this->withItems($rows);
    }

    /**
     * A member's row of an item, with a row lock until the transaction ends; null when the member has none.
     *
     * @return array<string, mixed>|null
     * @throws DatabaseError
     */
    public function lockOf(string $profileId, string $itemId): ?array
    {
        $table = $this->table(GamificationTables::INVENTORIES);
        $wpdb = $this->db;

        return $this->row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE profile_id = %s AND item_id = %s FOR UPDATE',
                $table,
                $profileId,
                $itemId
            ),
            $table
        );
    }

    /**
     * A row of this member by its `_id`, with a row lock until the transaction ends; null when it is not theirs.
     *
     * @return array<string, mixed>|null
     * @throws DatabaseError
     */
    public function lockMine(string $id, string $profileId): ?array
    {
        $table = $this->table(GamificationTables::INVENTORIES);
        $wpdb = $this->db;

        return $this->row(
            $wpdb->prepare('SELECT * FROM %i WHERE _id = %s AND profile_id = %s FOR UPDATE', $table, $id, $profileId),
            $table
        );
    }

    /**
     * A row with its item, read again (after a write of the same transaction).
     *
     * @return array{row: array<string, mixed>, item: array<string, mixed>|null}|null
     * @throws DatabaseError
     */
    public function withItem(string $id): ?array
    {
        $table = $this->table(GamificationTables::INVENTORIES);
        $wpdb = $this->db;
        $row = $this->row($wpdb->prepare('SELECT * FROM %i WHERE _id = %s', $table, $id), $table);

        return null === $row ? null : $this->withItems([$row])[0];
    }

    /**
     * Stores a new row.
     *
     * @param array<string, string|int|float|bool|null> $values Columns.
     * @throws DatabaseError A DuplicateRow when the member owns the item already.
     */
    public function insert(array $values): void
    {
        $this->insertRow(GamificationTables::INVENTORIES, $values);
    }

    /**
     * Adds one to a row's quantity, and activates it when asked (a length increase is active once bought).
     *
     * @throws DatabaseError
     */
    public function addOne(string $id, bool $activate): void
    {
        $table = $this->table(GamificationTables::INVENTORIES);
        $wpdb = $this->db;
        $this->write(
            $wpdb->prepare(
                'UPDATE %i SET quantity = quantity + 1, isActive = IF(%d = 1, 1, isActive) WHERE _id = %s',
                $table,
                $activate ? 1 : 0,
                $id
            ),
            $table,
            'update'
        );
    }

    /**
     * Activates or deactivates a row.
     *
     * @throws DatabaseError
     */
    public function setActive(string $id, bool $active): void
    {
        $table = $this->table(GamificationTables::INVENTORIES);
        $wpdb = $this->db;
        $this->write(
            $wpdb->prepare('UPDATE %i SET isActive = %d WHERE _id = %s', $table, $active ? 1 : 0, $id),
            $table,
            'update'
        );
    }

    /**
     * Deactivates the member's other active rows whose item has this effect (one frame, one name color, §5.9).
     *
     * @throws DatabaseError
     */
    public function deactivateOthers(string $profileId, string $effectType, string $exceptId): void
    {
        $inventories = $this->table(GamificationTables::INVENTORIES);
        $items = $this->table(GamificationTables::SHOP_ITEMS);
        $wpdb = $this->db;
        $this->write(
            $wpdb->prepare(
                'UPDATE %i i INNER JOIN %i s ON s._id = i.item_id SET i.isActive = 0 '
                . 'WHERE i.profile_id = %s AND i.isActive = 1 AND s.effectType = %s AND i._id <> %s',
                $inventories,
                $items,
                $profileId,
                $effectType,
                $exceptId
            ),
            $inventories,
            'update'
        );
    }

    /**
     * Takes one from a row's quantity, deleting the row at 0; answers what is left.
     *
     * @param int $quantity The row's quantity, read under its lock.
     * @throws DatabaseError
     */
    public function takeOne(string $id, int $quantity): int
    {
        $table = $this->table(GamificationTables::INVENTORIES);
        $wpdb = $this->db;
        if ($quantity <= 1) {
            $this->write($wpdb->prepare('DELETE FROM %i WHERE _id = %s', $table, $id), $table, 'delete from');

            return 0;
        }
        $this->write(
            $wpdb->prepare('UPDATE %i SET quantity = quantity - 1 WHERE _id = %s', $table, $id),
            $table,
            'update'
        );

        return $quantity - 1;
    }

    /**
     * The rows with their items, read in one statement.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array{row: array<string, mixed>, item: array<string, mixed>|null}>
     * @throws DatabaseError
     */
    private function withItems(array $rows): array
    {
        if ([] === $rows) {
            return [];
        }
        $ids = array_values(array_unique(array_map(static fn (array $row): string => (string) $row['item_id'], $rows)));
        $table = $this->table(GamificationTables::SHOP_ITEMS);
        $wpdb = $this->db;
        $items = [];
        foreach (
            $this->rows(
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one per id.
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE _id IN (' . implode(', ', array_fill(0, count($ids), '%s')) . ')',
                    $table,
                    ...$ids
                ),
                $table
            ) as $item
        ) {
            $items[(string) $item['_id']] = $item;
        }

        return array_map(
            static fn (array $row): array => ['row' => $row, 'item' => $items[(string) $row['item_id']] ?? null],
            $rows
        );
    }
}
