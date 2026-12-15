<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Shop;

use RuntimeException;

/**
 * A purchase, equip, unequip or use the store refuses (specs/gamification.md §5.8–§5.11), with the cloud's text as
 * it is; the transaction rolls back and nothing is written.
 */
final class StoreRefused extends RuntimeException
{
    public const ITEM_NOT_FOUND = 'Item not found or inactive';
    public const INSUFFICIENT = 'Insufficient funds or profile not found';
    public const ALREADY_OWNED = 'You already own this item';
    public const NOT_IN_INVENTORY = 'Item not found in inventory';
    public const CONSUMABLE = 'Cannot equip a consumable item';
    public const NOT_AVAILABLE = 'Item not available';
    public const NOT_CONSUMABLE = 'This item is not consumable';

    /**
     * @param string $message One of the constants.
     */
    public static function because(string $message): self
    {
        return new self($message);
    }
}
