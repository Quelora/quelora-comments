<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Access;

use InvalidArgumentException;

/**
 * A block list entry that BlockList::add() refuses; `reason` is one of the constants, the admin API's error code.
 */
final class InvalidBlockEntry extends InvalidArgumentException
{
    /** Not an IPv4 or IPv6 address or CIDR range, or a range wider than the list accepts. */
    public const INVALID = 'invalid_address';

    /** The address or range is listed already. */
    public const DUPLICATE = 'duplicate';

    /** The list holds BlockList::MAX_ENTRIES entries. */
    public const FULL = 'list_full';

    private function __construct(public string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function invalid(): self
    {
        return new self(self::INVALID, sprintf(
            'Enter an IPv4 or IPv6 address, or a CIDR range no wider than /%1$d (IPv4) or /%2$d (IPv6).',
            IpRange::MIN_PREFIX_V4,
            IpRange::MIN_PREFIX_V6
        ));
    }

    public static function duplicate(): self
    {
        return new self(self::DUPLICATE, 'This address or range is blocked already.');
    }

    public static function full(): self
    {
        return new self(self::FULL, sprintf('The block list holds %d entries, its maximum.', BlockList::MAX_ENTRIES));
    }
}
