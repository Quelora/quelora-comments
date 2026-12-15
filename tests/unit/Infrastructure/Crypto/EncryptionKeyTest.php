<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Crypto;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Crypto\EncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\InvalidEncryptionKey;

/**
 * Covers the key derivation of decision D11: the constant when defined, the WordPress salt otherwise.
 */
final class EncryptionKeyTest extends TestCase
{
    private const HEX = '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f';

    public function testUsesTheConstantWhenDefined(): void
    {
        $key = EncryptionKey::resolve(self::HEX, 'ignored salt');

        self::assertSame(hex2bin(self::HEX), $key->bytes());
    }

    public function testAcceptsUppercaseHexLikeTheCloud(): void
    {
        self::assertSame(hex2bin(self::HEX), EncryptionKey::fromHex(strtoupper(self::HEX))->bytes());
    }

    public function testFallsBackToTheAuthSaltWhenTheConstantIsNotDefined(): void
    {
        $key = EncryptionKey::resolve(null, 'auth key and salt');

        self::assertSame(hash('sha256', 'quelora-comments|auth key and salt', true), $key->bytes());
        self::assertSame(32, strlen($key->bytes()));
    }

    public function testDifferentSaltsGiveDifferentKeys(): void
    {
        self::assertNotSame(
            EncryptionKey::fromAuthSalt('first')->bytes(),
            EncryptionKey::fromAuthSalt('second')->bytes()
        );
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedConstants(): iterable
    {
        yield 'empty' => [''];
        yield 'too short' => [substr(self::HEX, 2)];
        yield 'too long' => [self::HEX . '00'];
        yield 'not hex' => [str_repeat('g', 64)];
        yield 'trailing newline' => [self::HEX . "\n"];
        yield 'not a string' => [123];
        yield 'false' => [false];
    }

    /**
     * A malformed constant is an error, never a silent fallback to the salt.
     *
     * @dataProvider malformedConstants
     */
    public function testRejectsAMalformedConstant(mixed $constant): void
    {
        $this->expectException(InvalidEncryptionKey::class);
        EncryptionKey::resolve($constant, 'salt');
    }

    public function testKeepsTheBytesOutOfDebugOutput(): void
    {
        $dump = print_r(EncryptionKey::fromHex(str_repeat('41', 32)), true);

        self::assertStringNotContainsString('AAAA', $dump);
    }
}
