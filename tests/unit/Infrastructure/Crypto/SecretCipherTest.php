<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Crypto;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Crypto\EncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;
use Quelora\Comments\Tests\Unit\Doubles\FixedKeySource;

/**
 * Covers the secret cipher: compatibility with the original cipher.js, round trips, and failures.
 */
final class SecretCipherTest extends TestCase
{
    /**
     * Ciphers written by the original `quelora-common/utils/cipher.js` with FixedKeySource::VECTOR_KEY.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function originalVectors(): iterable
    {
        yield 'multibyte and astral' => [
            '7895a90e93af87f96625e30fdbf6988b:c9ee15014482d4d243723cc18a0d16ae4dfc59cc30234a9ea0466bc45a5584c9',
            'sk-test-ñandú-🔑',
        ];
        yield 'one character' => ['960d7c7bd407695f9db0ef9c3dd4d6f3:a8af5053a7b830f5feda2459ce7e0eae', 'a'];
    }

    /**
     * @dataProvider originalVectors
     */
    public function testDecryptsCiphersOfTheOriginal(string $stored, string $plaintext): void
    {
        self::assertSame($plaintext, $this->cipher()->decrypt($stored)->reveal());
    }

    public function testRoundTrips(): void
    {
        $cipher = $this->cipher();

        self::assertSame('sk-live-123', $cipher->decrypt($cipher->encrypt('sk-live-123'))->reveal());
        self::assertSame(str_repeat('x', 255), $cipher->decrypt($cipher->encrypt(str_repeat('x', 255)))->reveal());
    }

    public function testWritesLowercaseHexIvColonCiphertext(): void
    {
        $stored = $this->cipher()->encrypt('sixteen bytes!!!');

        // 16 bytes of plaintext take two AES blocks with PKCS#7 padding.
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}:[0-9a-f]{64}$/', $stored);
    }

    public function testUsesAFreshIvForEveryEncryption(): void
    {
        $cipher = $this->cipher();

        $first = $cipher->encrypt('same secret');
        $second = $cipher->encrypt('same secret');

        self::assertNotSame(explode(':', $first)[0], explode(':', $second)[0]);
        self::assertNotSame($first, $second);
    }

    public function testRefusesToEncryptAnEmptySecret(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->cipher()->encrypt('');
    }

    public function testReadsTheKeyOnlyWhenItIsNeeded(): void
    {
        $keys = FixedKeySource::vectorKey();
        $cipher = new SecretCipher($keys);
        self::assertSame(0, $keys->calls);

        $cipher->encrypt('x');
        self::assertSame(1, $keys->calls);
    }

    public function testIgnoresPartsAfterTheSecondLikeTheOriginal(): void
    {
        $stored = '960d7c7bd407695f9db0ef9c3dd4d6f3:a8af5053a7b830f5feda2459ce7e0eae:extra';

        self::assertSame('a', $this->cipher()->decrypt($stored)->reveal());
    }

    public function testCannotDecryptWithAnotherKey(): void
    {
        $stored = $this->cipher()->encrypt('sk-live-123');
        $other = new SecretCipher(new FixedKeySource(EncryptionKey::fromAuthSalt('rotated salt')));

        $this->expectException(UndecryptableSecret::class);
        $other->decrypt($stored);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function garbled(): iterable
    {
        $iv = '7895a90e93af87f96625e30fdbf6988b';
        $data = 'c9ee15014482d4d243723cc18a0d16ae4dfc59cc30234a9ea0466bc45a5584c9';

        yield 'empty' => [''];
        yield 'no separator' => [$iv . $data];
        yield 'empty ciphertext' => [$iv . ':'];
        yield 'empty iv' => [':' . $data];
        yield 'short iv' => [substr($iv, 2) . ':' . $data];
        yield 'odd-length hex' => [$iv . ':' . substr($data, 1)];
        yield 'not hex' => [$iv . ':' . str_repeat('zz', 32)];
        yield 'not a block multiple' => [$iv . ':' . substr($data, 2)];
        yield 'last block tampered' => [$iv . ':' . substr($data, 0, -2) . 'ff'];
        yield 'plaintext stored by mistake' => ['sk-live-123'];
    }

    /**
     * @dataProvider garbled
     */
    public function testRejectsGarbledOrTamperedCiphers(string $stored): void
    {
        $this->expectException(UndecryptableSecret::class);
        $this->cipher()->decrypt($stored);
    }

    public function testFailuresLeaveNoOpenSslErrorBehind(): void
    {
        try {
            $this->cipher()->decrypt('7895a90e93af87f96625e30fdbf6988b:' . str_repeat('00', 32));
        } catch (UndecryptableSecret $e) {
            // Expected.
        }

        self::assertFalse(openssl_error_string());
    }

    private function cipher(): SecretCipher
    {
        return new SecretCipher(FixedKeySource::vectorKey());
    }
}
