<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Id;

use Closure;
use InvalidArgumentException;

/**
 * Generates MongoDB-compatible ObjectIds (specs/identifiers.md, "ObjectId").
 *
 * Layout: 4-byte Unix time, 5 random bytes fixed for the generator, 3-byte counter that starts at a random value and
 * wraps at 0xFFFFFF. Ids made in different seconds sort by creation time; ids made in the same second sort by the
 * counter, except across a counter wrap, exactly as MongoDB's. The plugin wires one generator per request, so the
 * random part is fixed per PHP process as the spec requires.
 */
final class ObjectIdGenerator
{
    private const COUNTER_MASK = 0xFFFFFF;

    /** @var Closure(): int */
    private Closure $clock;

    private string $processRandom;

    private int $counter;

    /**
     * @param Closure(): int $clock         Returns the current Unix time in seconds.
     * @param string         $processRandom Exactly 5 bytes.
     * @param int            $counterStart  Counter value before the first id; the first id uses the next value.
     */
    public function __construct(Closure $clock, string $processRandom, int $counterStart)
    {
        if (5 !== strlen($processRandom)) {
            throw new InvalidArgumentException('The process random part must be 5 bytes.');
        }
        if ($counterStart < 0 || $counterStart > self::COUNTER_MASK) {
            throw new InvalidArgumentException('The counter must be between 0 and 0xFFFFFF.');
        }

        $this->clock = $clock;
        $this->processRandom = $processRandom;
        $this->counter = $counterStart;
    }

    /**
     * A generator seeded from the system clock and a cryptographic random source.
     */
    public static function fromSystem(): self
    {
        return new self(
            static fn (): int => time(),
            random_bytes(5),
            random_int(0, self::COUNTER_MASK)
        );
    }

    /**
     * A new id: 24 lowercase hexadecimal characters.
     */
    public function generate(): string
    {
        return $this->generateAt(($this->clock)());
    }

    /**
     * A new id whose time part is the given Unix time instead of now: the id of a row created in the past (an
     * imported comment), so that ordering by `_id` stays chronological (specs/identifiers.md, "Ordering").
     *
     * @throws InvalidArgumentException When the time does not fit in 4 bytes.
     */
    public function generateAt(int $time): string
    {
        $this->counter = ($this->counter + 1) & self::COUNTER_MASK;

        if ($time < 0 || $time > 0xFFFFFFFF) {
            throw new InvalidArgumentException('The timestamp does not fit in 4 bytes.');
        }

        return bin2hex(pack('N', $time) . $this->processRandom . substr(pack('N', $this->counter), 1, 3));
    }
}
