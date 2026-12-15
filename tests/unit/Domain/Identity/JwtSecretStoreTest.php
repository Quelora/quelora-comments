<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Identity;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Identity\Base64Url;
use Quelora\Comments\Domain\Identity\JwtSecretStore;
use Quelora\Comments\Infrastructure\Crypto\EncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\FixedKeySource;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;

/**
 * Covers the generation, encrypted storage and replacement of the token signing secret.
 */
final class JwtSecretStoreTest extends TestCase
{
    private InMemoryOptionStore $options;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
    }

    public function testEnsureStoresA64ByteSecretEncryptedAndNotAutoloaded(): void
    {
        $store = $this->store(FixedKeySource::vectorKey());

        $store->ensure();

        $stored = $this->options->get(OptionNames::JWT_SECRET);
        self::assertIsString($stored);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}:[0-9a-f]+$/', $stored, 'The cipher format.');
        self::assertFalse($this->options->autoload[OptionNames::JWT_SECRET]);
        $plaintext = $store->secret()->reveal();
        self::assertSame(str_repeat("\x07", 64), Base64Url::decode($plaintext));
        self::assertStringNotContainsString($plaintext, $stored);
    }

    public function testTheStoredSecretIsKeptAcrossInstances(): void
    {
        $first = $this->store(FixedKeySource::vectorKey())->secret()->reveal();

        $second = $this->store(FixedKeySource::vectorKey(), "\x09")->secret()->reveal();

        self::assertSame($first, $second);
    }

    public function testASecretTheKeyCannotReadIsReplaced(): void
    {
        $this->store(FixedKeySource::vectorKey())->ensure();
        $oldCipher = $this->options->get(OptionNames::JWT_SECRET);

        $otherKey = new FixedKeySource(EncryptionKey::fromHex(str_repeat('ab', 32)));
        $replaced = $this->store($otherKey, "\x09")->secret();

        self::assertSame(str_repeat("\x09", 64), Base64Url::decode($replaced->reveal()));
        self::assertNotSame($oldCipher, $this->options->get(OptionNames::JWT_SECRET));
        self::assertSame($replaced->reveal(), $this->store($otherKey, "\x0a")->secret()->reveal());
    }

    public function testEnsureRecreatesASecretRemovedAfterItWasRead(): void
    {
        $store = $this->store(FixedKeySource::vectorKey());
        $store->secret();
        $this->options->delete(OptionNames::JWT_SECRET);

        $store->ensure();

        self::assertTrue($this->options->has(OptionNames::JWT_SECRET));
    }

    public function testRotateReplacesTheSecret(): void
    {
        $store = $this->store(FixedKeySource::vectorKey());
        $before = $store->secret()->reveal();

        $after = $this->store(FixedKeySource::vectorKey(), "\x0b")->rotate()->reveal();

        self::assertNotSame($before, $after);
        self::assertSame($after, $this->store(FixedKeySource::vectorKey())->secret()->reveal());
    }

    private function store(FixedKeySource $keys, string $byte = "\x07"): JwtSecretStore
    {
        return new JwtSecretStore(
            $this->options,
            new SecretCipher($keys),
            static fn (int $length): string => str_repeat($byte, $length)
        );
    }
}
