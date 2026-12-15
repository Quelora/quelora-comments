<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\Giphy;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Crypto\EncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Settings\Site\GiphySettings;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Integrations\Giphy\GifSwitch;
use Quelora\Comments\Tests\Unit\Doubles\FixedKeySource;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;

/**
 * The GIF switch (decision D35): the administrator's `postConfig.comments.allowGif`, and a stored key.
 */
final class GifSwitchTest extends TestCase
{
    public function testTheSwitchIsTheSitesPostDefault(): void
    {
        $this->assertTrue(GifSwitch::on(['comments' => ['allowGif' => true]]));
        $this->assertFalse(GifSwitch::on(['comments' => ['allowGif' => false]]));
        $this->assertFalse(GifSwitch::on(['comments' => ['allowGif' => 'true']]), 'Only true counts.');
        $this->assertFalse(GifSwitch::on(['comments' => []]));
        $this->assertFalse(GifSwitch::on([]));
    }

    public function testGifsAreReadyOnlyWithTheSwitchAndAKey(): void
    {
        $on = ['comments' => ['allowGif' => true]];
        $off = ['comments' => ['allowGif' => false]];

        $this->assertTrue(GifSwitch::ready($on, $this->giphy('synthetic-giphy-key-0001')));
        $this->assertFalse(GifSwitch::ready($on, $this->giphy('')));
        $this->assertFalse(GifSwitch::ready($off, $this->giphy('synthetic-giphy-key-0001')));
    }

    public function testAKeyThatCannotBeDecryptedIsNoKey(): void
    {
        $options = new InMemoryOptionStore();
        (new SiteSettingsStore($options, new SecretCipher(FixedKeySource::vectorKey())))
            ->save(['giphy' => ['apiKey' => 'synthetic-giphy-key-0001']]);
        $otherSite = new SecretCipher(new FixedKeySource(EncryptionKey::fromHex(str_repeat('ab', 32))));

        $this->assertFalse(GifSwitch::hasKey((new SiteSettingsStore($options, $otherSite))->load()->giphy()));
    }

    private function giphy(string $key): GiphySettings
    {
        $store = new SiteSettingsStore(new InMemoryOptionStore(), new SecretCipher(FixedKeySource::vectorKey()));
        $store->save(['giphy' => ['apiKey' => $key]]);

        return $store->load()->giphy();
    }
}
