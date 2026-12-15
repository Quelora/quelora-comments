<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Shop;

use Quelora\Comments\Extensions\Gamification\Engine\GamificationProfile;
use Quelora\Comments\Extensions\Gamification\Engine\Ledger;
use Quelora\Comments\Extensions\Gamification\Engine\LedgerRow;
use Quelora\Comments\Extensions\Gamification\Engine\ProfileStore;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Throwable;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the refusals go out as JSON, never as HTML.

/**
 * Purchases, equips, unequips and uses (specs/gamification.md §5.8–§5.11), each in one transaction that first locks
 * the member's gamification row, the row the tick, the claims and the administrator's adjustments lock (§4.4): two
 * purchases of one member, or a purchase and a payment, run one after the other, and each decides on the balance and
 * the items the other committed. So a balance never goes below zero (the debit is also conditional) and one item is
 * never owned twice (the unique key of the inventory is the last guard, G34). The cloud debited before it checked
 * ownership and could lose the coins (G22).
 *
 * A refusal rolls back having written nothing.
 */
final class Store
{
    public function __construct(
        private Transaction $transaction,
        private ProfileStore $profiles,
        private ShopItems $items,
        private Inventories $inventories,
        private Ledger $ledger,
        private ObjectIdGenerator $ids
    ) {
    }

    /**
     * Buys an item (§5.8): the coins go, the item comes (one more of a consumable or of a length increase), and a
     * `SPEND` row explains it.
     *
     * @param string|null $itemId    The item `_id`; null when the request's id was not one.
     * @param bool        $gifUnlock Whether the GIF unlock is sold (§9.4).
     * @param string      $now       `datetime(3)` UTC.
     * @return array{balance: int, item: array<string, mixed>} The new balance and the item.
     * @throws StoreRefused When it cannot be bought.
     * @throws DatabaseError
     * @throws Throwable Whatever failed, after the rollback.
     */
    public function buy(string $profileId, ?string $itemId, bool $gifUnlock, string $now): array
    {
        return $this->transaction->run(function () use ($profileId, $itemId, $gifUnlock, $now): array {
            // The lock comes first: under snapshot isolation (MariaDB's default since 11.6), a locking read of a row
            // another purchase changed after this transaction's first read fails instead of waiting.
            $profile = $this->profiles->lockExisting($profileId);
            $item = null === $itemId ? null : $this->items->find($itemId);
            if (null === $item || !self::forSale($item, $gifUnlock)) {
                throw StoreRefused::because(StoreRefused::ITEM_NOT_FOUND);
            }
            $price = (int) $item['priceCoins'];
            if (null === $profile || $profile->walletBalance < $price) {
                throw StoreRefused::because(StoreRefused::INSUFFICIENT);
            }
            $effect = (string) $item['effectType'];
            $type = (string) $item['type'];
            $owned = $this->inventories->lockOf($profileId, (string) $item['_id']);
            if (null !== $owned && !ItemEffect::stacks($effect, $type)) {
                throw StoreRefused::because(StoreRefused::ALREADY_OWNED);
            }
            if ($price > 0 && !$this->profiles->spend($profileId, $price, $now)) {
                throw StoreRefused::because(StoreRefused::INSUFFICIENT);
            }
            $active = ItemEffect::CHAR_LIMIT_INCREASE === $effect;
            if (null === $owned) {
                $this->inventories->insert([
                    '_id' => $this->ids->generate(),
                    'profile_id' => $profileId,
                    'item_id' => (string) $item['_id'],
                    'quantity' => 1,
                    'isActive' => $active,
                    // A copy of the item's metadata, kept for the shape; reads use the current item (G25).
                    'metadata' => (string) $item['metadata'],
                    'created_at' => $now,
                ]);
            } else {
                $this->inventories->addOne((string) $owned['_id'], $active);
            }
            $this->ledger->insert(new LedgerRow(
                $this->ids->generate(),
                $profileId,
                -$price,
                0,
                LedgerRow::SPEND,
                LedgerRow::SOURCE_SHOP,
                (string) $item['_id'],
                self::description('Bought: ' . (string) $item['name']),
                $now
            ));

            return ['balance' => $profile->walletBalance - $price, 'item' => $item];
        });
    }

    /**
     * Equips a permanent item (§5.9): the member's other active item of the same effect is taken off (one frame, one
     * name color; length increases all count, G23), and a frame becomes the member's equipped frame.
     *
     * @param string|null $inventoryId The row `_id`; null when the request's id was not one.
     * @param string      $now         `datetime(3)` UTC.
     * @return array{row: array<string, mixed>, item: array<string, mixed>|null} The row after the change.
     * @throws StoreRefused
     * @throws DatabaseError
     * @throws Throwable
     */
    public function equip(string $profileId, ?string $inventoryId, string $now): array
    {
        return $this->transaction->run(function () use ($profileId, $inventoryId, $now): array {
            [$row, $item] = $this->mine($profileId, $inventoryId, StoreRefused::NOT_IN_INVENTORY);
            if (null === $item || !ItemEffect::isSupported((string) $item['effectType'])) {
                throw StoreRefused::because(StoreRefused::NOT_IN_INVENTORY);
            }
            if (ItemEffect::CONSUMABLE === (string) $item['type']) {
                throw StoreRefused::because(StoreRefused::CONSUMABLE);
            }
            $effect = (string) $item['effectType'];
            if (ItemEffect::CHAR_LIMIT_INCREASE !== $effect) {
                $this->inventories->deactivateOthers($profileId, $effect, (string) $row['_id']);
            }
            $this->inventories->setActive((string) $row['_id'], true);
            if (ItemEffect::PROFILE_FRAME === $effect) {
                $metadata = self::metadata($item);
                $this->profiles->setFrame(
                    $profileId,
                    is_string($metadata['assetUrl'] ?? null) ? $metadata['assetUrl'] : null,
                    'SQUARED' === ($metadata['shape'] ?? null) ? 'SQUARED' : 'CIRCULAR',
                    $now
                );
            }

            return $this->reread((string) $row['_id']);
        });
    }

    /**
     * Takes an item off (§5.10); a frame that was worn leaves the member without one.
     *
     * @param string|null $inventoryId The row `_id`; null when the request's id was not one.
     * @param string      $now         `datetime(3)` UTC.
     * @return array{row: array<string, mixed>, item: array<string, mixed>|null} The row after the change.
     * @throws StoreRefused
     * @throws DatabaseError
     * @throws Throwable
     */
    public function unequip(string $profileId, ?string $inventoryId, string $now): array
    {
        return $this->transaction->run(function () use ($profileId, $inventoryId, $now): array {
            [$row, $item] = $this->mine($profileId, $inventoryId, StoreRefused::NOT_IN_INVENTORY);
            if (null === $item || !ItemEffect::isSupported((string) $item['effectType'])) {
                throw StoreRefused::because(StoreRefused::NOT_IN_INVENTORY);
            }
            $this->inventories->setActive((string) $row['_id'], false);
            if (ItemEffect::PROFILE_FRAME === (string) $item['effectType'] && 1 === (int) $row['isActive']) {
                $this->profiles->setFrame($profileId, null, 'CIRCULAR', $now);
            }

            return $this->reread((string) $row['_id']);
        });
    }

    /**
     * Uses one of a consumable (§5.11): a streak freeze goes to the member's reserve (§9.5). No ledger row, as the
     * cloud.
     *
     * @param string|null $inventoryId The row `_id`; null when the request's id was not one.
     * @param string      $now         `datetime(3)` UTC.
     * @return array{remaining: int, effect: string}
     * @throws StoreRefused
     * @throws DatabaseError
     * @throws Throwable
     */
    public function use(string $profileId, ?string $inventoryId, string $now): array
    {
        return $this->transaction->run(function () use ($profileId, $inventoryId, $now): array {
            [$row, $item] = $this->mine($profileId, $inventoryId, StoreRefused::NOT_AVAILABLE);
            $quantity = (int) $row['quantity'];
            if ($quantity < 1) {
                throw StoreRefused::because(StoreRefused::NOT_AVAILABLE);
            }
            if (
                null === $item
                || ItemEffect::CONSUMABLE !== (string) $item['type']
                || !ItemEffect::isSupported((string) $item['effectType'])
            ) {
                throw StoreRefused::because(StoreRefused::NOT_CONSUMABLE);
            }
            $remaining = $this->inventories->takeOne((string) $row['_id'], $quantity);
            $effect = (string) $item['effectType'];
            if (ItemEffect::STREAK_FREEZE === $effect) {
                $this->profiles->addFreeze($profileId, $now);
            }

            return ['remaining' => $remaining, 'effect' => $effect];
        });
    }

    /**
     * Whether the shop sells an item (§5.6): active, of a supported effect, the GIF unlock only while it is required.
     *
     * @param array<string, mixed> $item
     */
    public static function forSale(array $item, bool $gifUnlock): bool
    {
        $effect = (string) $item['effectType'];

        return 1 === (int) $item['active']
            && ItemEffect::isSupported($effect)
            && ($gifUnlock || ItemEffect::UNLOCK_MEDIA_GIF !== $effect);
    }

    /**
     * The member's locked gamification row and their locked inventory row with its item; a member who never earned
     * owns nothing.
     *
     * @param string $refusal The route's text when the row is not the member's.
     * @return array{array<string, mixed>, array<string, mixed>|null}
     * @throws StoreRefused
     * @throws DatabaseError
     */
    private function mine(string $profileId, ?string $inventoryId, string $refusal): array
    {
        $profile = $this->profiles->lockExisting($profileId);
        $row = null === $profile || null === $inventoryId
            ? null
            : $this->inventories->lockMine($inventoryId, $profileId);
        if (!$profile instanceof GamificationProfile || null === $row) {
            throw StoreRefused::because($refusal);
        }

        return [$row, $this->items->find((string) $row['item_id'])];
    }

    /**
     * A row with its item, read again after a change.
     *
     * @return array{row: array<string, mixed>, item: array<string, mixed>|null}
     * @throws DatabaseError
     */
    private function reread(string $id): array
    {
        $read = $this->inventories->withItem($id);
        if (null === $read) {
            throw new DatabaseError('The inventory row could not be read back.');
        }

        return $read;
    }

    /**
     * An item's metadata as an array.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function metadata(array $item): array
    {
        $metadata = json_decode((string) $item['metadata'], true);

        return is_array($metadata) ? $metadata : [];
    }

    /**
     * A ledger description within the column's 191 characters.
     */
    private static function description(string $text): string
    {
        return mb_substr($text, 0, 191);
    }
}
