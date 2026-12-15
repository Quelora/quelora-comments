<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\RateLimit;

/**
 * How many comment list reads (threads, replies, nested trees) one address may make without a member token, per
 * minute and per hour (decision D140); 0 turns a limit off. The defaults are far above what a person reading the site
 * makes, even many people behind one shared address: they stop copying the site's comments wholesale, not reading.
 *
 * @immutable
 */
final class ReadLimits
{
    /** Default reads per address per minute. */
    public const PER_MINUTE = 300;

    /** Default reads per address per hour. */
    public const PER_HOUR = 6000;

    /** The lowest limit accepted, apart from 0 (off): lower ones would refuse ordinary reading. */
    public const MINIMUM = 10;

    /** The highest limit accepted. */
    public const MAXIMUM = 1000000;

    /**
     * @param int $perMinute Reads per minute; 0 for no limit.
     * @param int $perHour   Reads per hour; 0 for no limit.
     */
    public function __construct(public int $perMinute, public int $perHour)
    {
    }

    public static function defaults(): self
    {
        return new self(self::PER_MINUTE, self::PER_HOUR);
    }

    /**
     * The limits of a stored or submitted object, or null when a value is not a valid limit.
     *
     * @param array<mixed> $values `perMinute` and `perHour`.
     */
    public static function fromArray(array $values): ?self
    {
        $perMinute = $values['perMinute'] ?? null;
        $perHour = $values['perHour'] ?? null;
        if (!self::valid($perMinute) || !self::valid($perHour)) {
            return null;
        }

        return new self($perMinute, $perHour);
    }

    /**
     * Whether a value is a limit: 0, or an integer from MINIMUM to MAXIMUM.
     *
     * @phpstan-assert-if-true int $value
     */
    public static function valid(mixed $value): bool
    {
        return is_int($value) && (0 === $value || ($value >= self::MINIMUM && $value <= self::MAXIMUM));
    }

    /**
     * Whether both limits are off.
     */
    public function off(): bool
    {
        return 0 === $this->perMinute && 0 === $this->perHour;
    }

    /**
     * @return array{perMinute: int, perHour: int}
     */
    public function toArray(): array
    {
        return ['perMinute' => $this->perMinute, 'perHour' => $this->perHour];
    }
}
