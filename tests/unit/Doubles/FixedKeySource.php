<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Infrastructure\Crypto\EncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\KeySource;

/**
 * KeySource with a key chosen by the test; counts how often the key was asked for.
 */
final class FixedKeySource implements KeySource
{
    /**
     * The key of the original cipher.js test vectors: bytes 0x00 to 0x1f.
     */
    public const VECTOR_KEY = '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f';

    public int $calls = 0;

    public function __construct(public EncryptionKey $key)
    {
    }

    /**
     * The source of the test-vector key.
     */
    public static function vectorKey(): self
    {
        return new self(EncryptionKey::fromHex(self::VECTOR_KEY));
    }

    /**
     * {@inheritDoc}
     */
    public function key(): EncryptionKey
    {
        ++$this->calls;

        return $this->key;
    }
}
