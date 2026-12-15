<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Crypto;

use JsonSerializable;
use LogicException;
use WeakMap;

/**
 * A plaintext secret (an API key) that cannot reach the browser by accident (decision D46).
 *
 * Everything that may end up in a response or a log sees the mask: JSON encoding, var_dump() and print_r() give
 * `"********"` (or `""` when there is no secret), var_export() and (array) casts show no plaintext, serialize() and
 * clone fail, and string conversion is a fatal error rather than a silent leak. Only reveal() returns the plaintext,
 * and only server-side code that sends the key to its provider has a reason to call it. Instances are immutable.
 */
final class Secret implements JsonSerializable
{
    /**
     * What the admin API returns instead of a stored secret, and what the admin app sends back to keep it
     * (specs/admin-api.md §5.2).
     */
    public const MASK = '********';

    /**
     * Plaintexts by Secret, outside the objects themselves: no dump, cast or export of a Secret can reach a static
     * property, and the weak map lets each entry go with its object.
     *
     * @var WeakMap<Secret, string>|null
     */
    private static ?WeakMap $plaintexts = null;

    private bool $hasValue;

    private function __construct(string $plaintext)
    {
        self::plaintexts()[$this] = $plaintext;
        $this->hasValue = '' !== $plaintext;
    }

    /**
     * Wraps a plaintext secret.
     */
    public static function of(string $plaintext): self
    {
        return new self($plaintext);
    }

    /**
     * The absent secret.
     */
    public static function none(): self
    {
        return new self('');
    }

    /**
     * Whether a value is the mask sentinel the admin app sends back for an untouched secret.
     */
    public static function isMask(mixed $value): bool
    {
        return self::MASK === $value;
    }

    /**
     * Whether a secret is stored (the `hasValue` flag of D46).
     */
    public function hasValue(): bool
    {
        return $this->hasValue;
    }

    /**
     * What the browser may see: the mask when a secret is stored, `""` otherwise.
     */
    public function masked(): string
    {
        return $this->hasValue ? self::MASK : '';
    }

    /**
     * The plaintext, for server-side code that sends the secret to its provider. Never put it in a response.
     */
    public function reveal(): string
    {
        return self::plaintexts()[$this] ?? '';
    }

    /**
     * JSON encoding gives the mask, so a Secret placed in a response by mistake does not leak.
     */
    public function jsonSerialize(): string
    {
        return $this->masked();
    }

    /**
     * Debug output gives the mask.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['value' => $this->masked()];
    }

    /**
     * Refuses serialization: a serialized secret would end up in a cache or an option in plain text.
     *
     * @return array<string, mixed>
     *
     * @throws LogicException Always.
     */
    public function __serialize(): array
    {
        throw new LogicException('A secret cannot be serialized.');
    }

    /**
     * Refuses cloning: a clone would not be in the plaintext map. Secrets are immutable, so a copy is never needed.
     *
     * @throws LogicException Always.
     */
    public function __clone()
    {
        throw new LogicException('A secret cannot be cloned.');
    }

    /**
     * @return WeakMap<Secret, string>
     */
    private static function plaintexts(): WeakMap
    {
        if (null === self::$plaintexts) {
            self::$plaintexts = new WeakMap();
        }

        return self::$plaintexts;
    }
}
