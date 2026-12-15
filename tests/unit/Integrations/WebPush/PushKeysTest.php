<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\WebPush;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Identity\Base64Url;
use Quelora\Comments\Infrastructure\Crypto\EncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Integrations\WebPush\P256;
use Quelora\Comments\Integrations\WebPush\PushKeys;
use Quelora\Comments\Tests\Unit\Doubles\FixedKeySource;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;

/**
 * The site's push switch and VAPID keys: made on the first switch-on, the private key encrypted at rest and never
 * autoloaded, the public key in an autoloaded option the pages read.
 */
final class PushKeysTest extends TestCase
{
    private InMemoryOptionStore $options;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
    }

    public function testPushIsOffWithoutKeysUntilTurnedOn(): void
    {
        $keys = $this->keys();

        $this->assertSame(['enabled' => false, 'publicKey' => null, 'createdAt' => null], $keys->state());
        $this->assertFalse($keys->enabled());
        $this->assertNull($keys->publicKey());
        $this->assertNull($keys->signingKeys());
        $this->assertFalse($keys->unreadable());
    }

    public function testTurningPushOnMakesAKeyPairStoredApart(): void
    {
        $keys = $this->keys();

        $keys->setEnabled(true);

        $state = $keys->state();
        $this->assertTrue($state['enabled']);
        $this->assertSame(1_800_000_000, $state['createdAt']);
        $this->assertSame($state['publicKey'], $keys->publicKey());
        $public = Base64Url::decode((string) $state['publicKey']);
        $this->assertTrue(P256::isPublicKey((string) $public));
        $pair = $keys->signingKeys();
        $this->assertNotNull($pair);
        $this->assertSame($public, $pair[1]);
        $this->assertTrue(P256::verify('x', P256::sign('x', $pair[0], $pair[1]), $pair[1]));
        // The private key is encrypted and not autoloaded; the public state is autoloaded and holds no secret.
        $stored = (string) $this->options->get(OptionNames::PUSH_PRIVATE_KEY);
        $this->assertStringNotContainsString(Base64Url::encode($pair[0]), $stored);
        $this->assertFalse($this->options->autoload[OptionNames::PUSH_PRIVATE_KEY]);
        $this->assertTrue($this->options->autoload[OptionNames::PUSH]);
        $this->assertStringNotContainsString(
            Base64Url::encode($pair[0]),
            (string) $this->options->get(OptionNames::PUSH)
        );
    }

    public function testTurningPushOffAndOnKeepsTheKeys(): void
    {
        $keys = $this->keys();
        $keys->setEnabled(true);
        $public = $keys->publicKey();

        $keys->setEnabled(false);
        $this->assertFalse($keys->enabled());
        $this->assertNull($keys->publicKey());
        $this->assertSame($public, $keys->state()['publicKey']);

        $keys->setEnabled(true);
        $this->assertSame($public, $keys->publicKey());
    }

    public function testRotatingMakesNewKeysAndKeepsTheSwitch(): void
    {
        $keys = $this->keys();
        $keys->setEnabled(true);
        $old = $keys->publicKey();

        $new = $keys->rotate();

        $this->assertNotSame($old, $new);
        $this->assertSame($new, $keys->publicKey());
        $this->assertTrue($keys->enabled());
        $this->assertSame(Base64Url::decode($new), $keys->signingKeys()[1] ?? null);
    }

    public function testAPrivateKeyThatNoLongerDecryptsIsReportedAndNotUsed(): void
    {
        $this->keys()->setEnabled(true);
        $other = new PushKeys(
            $this->options,
            new SecretCipher(new FixedKeySource(EncryptionKey::fromHex(str_repeat('ab', 32))))
        );

        $this->assertTrue($other->enabled());
        $this->assertNull($other->signingKeys());
        $this->assertTrue($other->unreadable());

        $other->rotate();
        $this->assertFalse($other->unreadable());
        $this->assertNotNull($other->signingKeys());
    }

    public function testTheExportablePairIsTheSigningPairWithItsDate(): void
    {
        $keys = $this->keys();
        $this->assertNull($keys->exportable());

        $keys->setEnabled(true);

        $this->assertSame([...(array) $keys->signingKeys(), 1_800_000_000], $keys->exportable());
        $this->assertNull($this->otherCipher()->exportable());
    }

    public function testImportingTheSitesOwnPairChangesNothing(): void
    {
        $keys = $this->keys();
        $keys->setEnabled(true);
        [$private, $public, $created] = (array) $keys->exportable();
        $before = $this->options->get(OptionNames::PUSH_PRIVATE_KEY);

        $this->assertSame(PushKeys::IMPORT_UNCHANGED, $keys->import($private, $public, 1_700_000_000));

        $this->assertSame($before, $this->options->get(OptionNames::PUSH_PRIVATE_KEY));
        $this->assertSame($created, $keys->state()['createdAt']);
    }

    public function testImportingAnotherPairReplacesTheKeysAndKeepsTheSwitch(): void
    {
        foreach ([true, false] as $enabled) {
            $this->options = new InMemoryOptionStore();
            $keys = $this->keys();
            $keys->setEnabled(true);
            $keys->setEnabled($enabled);
            [$private, $public] = P256::generate();

            $this->assertSame(PushKeys::IMPORT_REPLACED, $keys->import($private, $public, 1_700_000_000));

            $this->assertSame([$private, $public], $keys->signingKeys());
            $this->assertSame(
                ['enabled' => $enabled, 'publicKey' => Base64Url::encode($public), 'createdAt' => 1_700_000_000],
                $keys->state()
            );
            $this->assertStringNotContainsString(
                Base64Url::encode($private),
                (string) $this->options->get(OptionNames::PUSH_PRIVATE_KEY)
            );
            $this->assertFalse($this->options->autoload[OptionNames::PUSH_PRIVATE_KEY]);
        }
    }

    public function testImportingIntoASiteWithoutKeysLeavesPushOff(): void
    {
        $keys = $this->keys();
        [$private, $public] = P256::generate();

        $this->assertSame(PushKeys::IMPORT_REPLACED, $keys->import($private, $public, null));

        $this->assertSame(
            ['enabled' => false, 'publicKey' => Base64Url::encode($public), 'createdAt' => 1_800_000_000],
            $keys->state()
        );
        $keys->setEnabled(true);
        $this->assertSame(Base64Url::encode($public), $keys->publicKey());
    }

    public function testImportingTheSitesPairAfterTheSaltsChangedRestoresIt(): void
    {
        $keys = $this->keys();
        $keys->setEnabled(true);
        [$private, $public, $created] = (array) $keys->exportable();
        // The same database on a server with other salts: the private key no longer decrypts.
        $moved = $this->otherCipher();
        $this->assertTrue($moved->unreadable());

        $this->assertSame(PushKeys::IMPORT_RESTORED, $moved->import($private, $public, null));

        $this->assertFalse($moved->unreadable());
        $this->assertSame([$private, $public], $moved->signingKeys());
        $this->assertTrue($moved->enabled());
        $this->assertSame($created, $moved->state()['createdAt']);
        $this->assertSame(PushKeys::IMPORT_UNCHANGED, $moved->import($private, $public, null));
    }

    public function testImportingAnotherPairWhileTheKeyIsUnreadableReplacesIt(): void
    {
        $this->keys()->setEnabled(true);
        $moved = $this->otherCipher();
        [$private, $public] = P256::generate();

        $this->assertSame(PushKeys::IMPORT_REPLACED, $moved->import($private, $public, null));

        $this->assertSame([$private, $public], $moved->signingKeys());
        $this->assertTrue($moved->enabled());
    }

    public function testAMalformedStoredStateReadsAsOff(): void
    {
        $this->options->set(OptionNames::PUSH, '{"enabled":true,"publicKey":"!!"}', true);

        $this->assertSame(['enabled' => false, 'publicKey' => null, 'createdAt' => null], $this->keys()->state());
    }

    /**
     * The site's keys read with another encryption key, as after the WordPress salts changed.
     */
    private function otherCipher(): PushKeys
    {
        return new PushKeys(
            $this->options,
            new SecretCipher(new FixedKeySource(EncryptionKey::fromHex(str_repeat('ab', 32)))),
            null,
            static fn (): int => 1_800_000_000
        );
    }

    private function keys(): PushKeys
    {
        return new PushKeys(
            $this->options,
            new SecretCipher(FixedKeySource::vectorKey()),
            null,
            static fn (): int => 1_800_000_000
        );
    }
}
