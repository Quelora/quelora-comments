<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\Translation;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Crypto\EncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Settings\Site\LanguageSettings;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Integrations\Translation\SiteLanguageDetector;
use Quelora\Comments\Integrations\Translation\TranslationProviders;
use Quelora\Comments\Tests\Unit\Doubles\FixedKeySource;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * Language detection with the site's `language` module (specs/services.md §7, decision D83): off without a provider
 * set up, the detected two letters, and `un` with a log line on any failure (fail open).
 */
final class SiteLanguageDetectorTest extends TestCase
{
    private const KEY = 'synthetic-detectlanguage-key-0001';

    /** @var list<string> */
    private array $log = [];

    public function testTheDetectedLanguageIsTwoLetters(): void
    {
        $http = RecordedRemoteHttp::translation('detectlanguage-region.json');

        $this->assertSame('zh', $this->detector($http, $this->language())->detect('Synthetic'));
        $this->assertSame('https://ws.detectlanguage.com/v3/detect', $http->requests[0]['url']);
        $this->assertSame(3.0, $http->requests[0]['timeout']);
        $this->assertSame([], $this->log);
    }

    public function testGoogleDetectsWithItsOwnKey(): void
    {
        $http = RecordedRemoteHttp::translation('google-detect.json');
        $settings = $this->language(['provider' => 'Google Translate', 'apiKey' => 'synthetic-google-key-0001']);

        $this->assertSame('es', $this->detector($http, $settings)->detect('Synthetic'));
        $this->assertSame(['X-Goog-Api-Key' => 'synthetic-google-key-0001'], $http->requests[0]['headers']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function notSetUp(): iterable
    {
        yield 'switched off' => [['enabled' => false]];
        yield 'no provider' => [['provider' => '']];
        yield 'a provider the plugin does not implement' => [['provider' => 'DLA']];
        yield 'no key' => [['apiKey' => '']];
    }

    /**
     * @dataProvider notSetUp
     * @param array<string, mixed> $module
     */
    public function testWithoutAProviderNothingIsDetected(array $module): void
    {
        $http = RecordedRemoteHttp::translation('detectlanguage.json');

        $this->assertNull($this->detector($http, $this->language($module))->detect('Synthetic'));
        $this->assertSame([], $http->requests);
        $this->assertSame([], $this->log);
    }

    /**
     * @return iterable<string, array{RecordedRemoteHttp}>
     */
    public static function failures(): iterable
    {
        yield 'timeout' => [RecordedRemoteHttp::failing('http_request_failed: cURL error 28: Operation timed out')];
        yield 'HTTP error' => [RecordedRemoteHttp::translation('detectlanguage-error-401.json', 401)];
        yield 'malformed answer' => [RecordedRemoteHttp::translation('detectlanguage-v02.json')];
    }

    /**
     * @dataProvider failures
     */
    public function testAFailureLabelsTheCommentUnknownAndIsLogged(RecordedRemoteHttp $http): void
    {
        $this->assertSame('un', $this->detector($http, $this->language())->detect('Private words'));
        $this->assertCount(1, $this->log);
        $this->assertStringStartsWith(
            'Quelora Comments: language detection failed, comment labeled "un". Detect Language API: ',
            $this->log[0]
        );
        $this->assertStringNotContainsString(self::KEY, $this->log[0]);
        $this->assertStringNotContainsString('Private words', $this->log[0]);
    }

    public function testAKeyThatCannotBeDecryptedIsAFailure(): void
    {
        $options = new InMemoryOptionStore();
        (new SiteSettingsStore($options, new SecretCipher(FixedKeySource::vectorKey())))
            ->save(['language' => ['enabled' => true, 'provider' => 'Detect Language API', 'apiKey' => self::KEY]]);
        $otherSite = new SecretCipher(new FixedKeySource(EncryptionKey::fromHex(str_repeat('ab', 32))));
        $http = RecordedRemoteHttp::translation('detectlanguage.json');

        $settings = (new SiteSettingsStore($options, $otherSite))->load()->language();

        $this->assertSame('un', $this->detector($http, $settings)->detect('Synthetic'));
        $this->assertSame([], $http->requests);
        $this->assertStringContainsString('cannot be decrypted', $this->log[0]);
    }

    private function detector(RecordedRemoteHttp $http, LanguageSettings $settings): SiteLanguageDetector
    {
        return new SiteLanguageDetector(
            static fn (): LanguageSettings => $settings,
            TranslationProviders::detectors($http, null),
            function (string $line): void {
                $this->log[] = $line;
            }
        );
    }

    /**
     * @param array<string, mixed> $module Values over a set-up Detect Language API module.
     */
    private function language(array $module = []): LanguageSettings
    {
        $store = new SiteSettingsStore(new InMemoryOptionStore(), new SecretCipher(FixedKeySource::vectorKey()));
        $store->save([
            'language' => $module + ['enabled' => true, 'provider' => 'Detect Language API', 'apiKey' => self::KEY],
        ]);

        return $store->load()->language();
    }
}
