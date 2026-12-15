<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\Translation;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Crypto\EncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\Site\TranslationSettings;
use Quelora\Comments\Integrations\Translation\TranslationProviders;
use Quelora\Comments\Tests\Unit\Doubles\FixedKeySource;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * The providers the plugin implements, their timeouts and when translation counts as set up (decision D83).
 */
final class TranslationProvidersTest extends TestCase
{
    public function testTheProvidersAreTheOnesTheSettingsOffer(): void
    {
        $http = RecordedRemoteHttp::body('{}');

        $this->assertSame(['Google Translate'], array_keys(TranslationProviders::translators($http, null)));
        $this->assertSame(
            ['Detect Language API', 'Google Translate'],
            array_keys(TranslationProviders::detectors($http, null))
        );
        $this->assertSame(TranslationProviders::TRANSLATORS, array_keys(TranslationProviders::translators($http, 1)));
        $this->assertSame(TranslationProviders::DETECTORS, array_keys(TranslationProviders::detectors($http, 1)));
    }

    /**
     * @return iterable<string, array{mixed, float}>
     */
    public static function timeouts(): iterable
    {
        yield 'unfiltered' => [5.0, 5.0];
        yield 'a number' => [2, 2.0];
        yield 'a numeric string' => ['7.5', 7.5];
        yield 'too short' => [0.1, 1.0];
        yield 'too long' => [60, 10.0];
        yield 'not a number' => ['soon', 5.0];
        yield 'null' => [null, 5.0];
        yield 'NAN' => [NAN, 5.0];
    }

    /**
     * @dataProvider timeouts
     */
    public function testATimeoutStaysWithinTheBounds(mixed $value, float $expected): void
    {
        $this->assertSame($expected, TranslationProviders::timeout($value, TranslationProviders::TRANSLATION_TIMEOUT));
    }

    public function testTranslationIsReadyWithTheSwitchAnImplementedProviderAndAKey(): void
    {
        $this->assertTrue(TranslationProviders::translationReady($this->translation([])));
        $this->assertFalse(TranslationProviders::translationReady($this->translation(['enabled' => false])));
        $this->assertFalse(TranslationProviders::translationReady($this->translation(['provider' => 'DeepL'])));
        $this->assertFalse(TranslationProviders::translationReady($this->translation(['apiKey' => ''])));
    }

    public function testAKeyThatCannotBeDecryptedIsNoKey(): void
    {
        $options = new InMemoryOptionStore();
        (new SiteSettingsStore($options, new SecretCipher(FixedKeySource::vectorKey())))
            ->save(['translation' => ['enabled' => true, 'provider' => 'Google Translate', 'apiKey' => 'k-0001']]);
        $otherSite = new SecretCipher(new FixedKeySource(EncryptionKey::fromHex(str_repeat('ab', 32))));

        $this->assertFalse(
            TranslationProviders::translationReady((new SiteSettingsStore($options, $otherSite))->load()->translation())
        );
    }

    /**
     * @param array<string, mixed> $module Values over a set-up Google Translate module.
     */
    private function translation(array $module): TranslationSettings
    {
        $store = new SiteSettingsStore(new InMemoryOptionStore(), new SecretCipher(FixedKeySource::vectorKey()));
        $store->save([
            'translation' => $module + [
                'enabled' => true,
                'provider' => 'Google Translate',
                'apiKey' => 'synthetic-google-key-0001',
            ],
        ]);

        return $store->load()->translation();
    }
}
