<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Access;

/**
 * One entry of the block list (decision D140): an address or CIDR range in canonical form (IpRange::canonical()),
 * the administrator's note and when it was added.
 *
 * @immutable
 */
final class BlockEntry
{
    /**
     * @param string $value The address or range, canonical.
     * @param string $note  Why it was added; may be empty.
     * @param int    $added When it was added, epoch seconds.
     */
    public function __construct(public string $value, public string $note, public int $added)
    {
    }

    /**
     * The entry as stored in the option.
     *
     * @return array{value: string, note: string, added: int}
     */
    public function toArray(): array
    {
        return ['value' => $this->value, 'note' => $this->note, 'added' => $this->added];
    }

    /**
     * The stored entry, or null when the stored value is not one (edited by hand or by another plugin).
     */
    public static function fromArray(mixed $stored): ?self
    {
        if (!is_array($stored) || !is_string($stored['value'] ?? null)) {
            return null;
        }
        $range = IpRange::parse($stored['value']);
        if (null === $range) {
            return null;
        }
        $note = is_string($stored['note'] ?? null) ? $stored['note'] : '';
        $added = is_int($stored['added'] ?? null) ? $stored['added'] : 0;

        return new self($range->canonical(), $note, $added);
    }
}
