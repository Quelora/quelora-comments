<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Settings\Site;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Crypto\EncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;
use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Site\SecretEndpoints;
use Quelora\Comments\Infrastructure\Settings\Site\SiteDefaults;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Tests\Unit\Doubles\FixedKeySource;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;

/**
 * Covers the `quelora_settings` option: defaults, validation on save, encryption of secrets and their masking.
 */
final class SiteSettingsStoreTest extends TestCase
{
    private const KEY = 'translation-key-plaintext';

    private InMemoryOptionStore $options;
    private FixedKeySource $keys;
    private SiteSettingsStore $store;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
        $this->keys = FixedKeySource::vectorKey();
        $this->store = new SiteSettingsStore($this->options, new SecretCipher($this->keys));
    }

    public function testAnUnsavedSiteGetsEveryModuleWithItsDefaults(): void
    {
        $config = $this->store->load()->forBrowser();

        self::assertTrue($config['entityConfig']['interactionPlacement']['deterministic'], 'D17');
        self::assertSame([], $config['login']['providers']);
        self::assertArrayNotHasKey('geolocation', $config, 'D48');
        self::assertSame(SiteDefaults::MODULES, $config);
        self::assertSame(0, $this->keys->calls, 'Nothing to decrypt, so the key is not read.');
    }

    public function testStoresSecretsEncryptedAndReturnsThemMasked(): void
    {
        $settings = $this->store->save([
            'translation' => ['enabled' => true, 'provider' => 'Google Translate', 'apiKey' => self::KEY],
            'toxicity' => ['providerDetails' => ['Perspective' => ['apiKey' => 'perspective-key', 'url' => '']]],
        ]);

        $raw = (string) $this->options->values[OptionNames::SETTINGS];
        self::assertStringNotContainsString(self::KEY, $raw);
        self::assertStringNotContainsString('perspective-key', $raw);
        $stored = json_decode($raw, true);
        self::assertIsArray($stored);
        self::assertArrayNotHasKey('apiKey', $stored['translation']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}:[0-9a-f]+$/', $stored['translation']['apiKeyCipher']);
        self::assertTrue($this->options->autoload[OptionNames::SETTINGS]);

        $browser = $settings->forBrowser();
        self::assertSame('********', $browser['translation']['apiKey']);
        self::assertArrayNotHasKey('apiKeyCipher', $browser['translation']);
        self::assertSame('********', $browser['toxicity']['providerDetails']['Perspective']['apiKey']);
        self::assertSame('', $browser['toxicity']['providerDetails']['Detoxifi']['apiKey']);
        self::assertSame('', $browser['giphy']['apiKey']);

        self::assertSame(self::KEY, $this->store->load()->secret('translation', 'apiKey')->reveal());
        self::assertSame('perspective-key', $this->store->load()->toxicity()->providerApiKey('Perspective')->reveal());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function moderationKeys(): iterable
    {
        yield 'a key' => [['apiKey' => 'sk-moderation-plaintext']];
        yield 'the mask' => [['apiKey' => '********']];
        yield 'a cipher' => [['apiKeyCipher' => '00112233445566778899aabbccddeeff:00']];
        yield 'a key and a cipher' => [['apiKey' => 'sk-moderation-plaintext', 'apiKeyCipher' => 'x']];
        yield 'a key that is not text' => [['apiKey' => 12345]];
    }

    /**
     * The plugin holds no AI key (WordPress.org review of 2026-12-27): the moderation asks WordPress's AI Client.
     *
     * @dataProvider moderationKeys
     * @param array<string, mixed> $key
     */
    public function testTheModerationKeyIsNeverStored(array $key): void
    {
        $settings = $this->store->save(['moderation' => ['enabled' => true, 'prompt' => 'Check {text}'] + $key]);

        self::assertSame(['moderation' => ['enabled' => true, 'prompt' => 'Check {text}']], $this->storedTree());
        self::assertStringNotContainsString('sk-moderation', (string) $this->options->values[OptionNames::SETTINGS]);
        self::assertSame('', $settings->forBrowser()['moderation']['apiKey'], 'The slot of the cloud\'s document.');
        self::assertFalse($settings->secretFlags()['moderation.apiKey']);
        self::assertFalse($settings->secret('moderation', 'apiKey')->hasValue());
        self::assertSame(0, $this->keys->calls, 'Nothing was encrypted.');
    }

    public function testAModerationKeyStoredByAnEarlierVersionIsNeitherUsedNorShownNorExported(): void
    {
        $cipher = (new SecretCipher($this->keys))->encrypt('sk-moderation-plaintext');
        $this->options->set(
            OptionNames::SETTINGS,
            (string) json_encode(['moderation' => ['enabled' => true, 'apiKeyCipher' => $cipher, 'apiKey' => 'plain']]),
            true
        );
        // A key that no longer decrypts is not even looked at.
        $this->keys->key = EncryptionKey::fromAuthSalt('new salt');

        $settings = $this->store->load();

        self::assertSame('', $settings->forBrowser()['moderation']['apiKey']);
        self::assertArrayNotHasKey('apiKeyCipher', $settings->forBrowser()['moderation']);
        self::assertFalse($settings->secretFlags()['moderation.apiKey']);
        self::assertSame([], $settings->unreadableSecrets());
        $export = $settings->forExport();
        self::assertSame('', $export['config']['moderation']['apiKey']->reveal());
        self::assertSame([], $export['unreadable']);
        self::assertTrue($settings->moderation()->enabled(), 'The rest of the module still reads.');

        // Any save, the thread's included, writes the configuration without it.
        $this->store->saveThread(['display' => 'drawer']);
        self::assertSame(['enabled' => true], $this->storedTree()['moderation']);
    }

    public function testAiModerationIsActiveWhenItIsOnAndWordPressHasTheAiClient(): void
    {
        $on = $this->store->save(['moderation' => ['enabled' => true]])->moderation();
        $kept = $this->store->save(['moderation' => ['enabled' => true, 'threadModeration' => true]])->moderation();
        $off = $this->store->save(['moderation' => ['enabled' => false]])->moderation();

        self::assertTrue($on->active(true), 'No key is asked for.');
        self::assertFalse($on->active(false), 'WordPress older than 7.0, or AI turned off.');
        self::assertFalse($off->active(true));

        // Moderation from the thread: always while AI moderation is not active, else the administrator's switch.
        self::assertFalse($on->threadModerationOn(true));
        self::assertTrue($on->threadModerationOn(false));
        self::assertTrue($kept->threadModerationOn(true));
        self::assertTrue($off->threadModerationOn(true));
        self::assertTrue($off->threadModerationOn(false));
    }

    public function testTheMaskKeepsTheStoredSecret(): void
    {
        $search = 'https://example.org/search';
        $this->store->save(['giphy' => ['apiKey' => 'giphy-key', 'searchUrl' => $search]]);
        $cipher = $this->storedTree()['giphy']['apiKeyCipher'];

        $this->store->save(['giphy' => ['apiKey' => '********', 'searchUrl' => $search]]);

        self::assertSame($cipher, $this->storedTree()['giphy']['apiKeyCipher'], 'Not even re-encrypted.');
        self::assertSame('giphy-key', $this->store->load()->giphy()->apiKey()->reveal());
        self::assertSame($search, $this->store->load()->giphy()->searchUrl());
    }

    public function testTheMaskIsRefusedWithANewUrl(): void
    {
        $this->store->save(['giphy' => ['apiKey' => 'giphy-key']]);
        $cipher = $this->storedTree()['giphy']['apiKeyCipher'];

        try {
            $this->store->save(['giphy' => ['apiKey' => '********', 'searchUrl' => 'https://example.org/search']]);
            self::fail('The mask went to a new URL (finding S-12).');
        } catch (InvalidSettings $refused) {
            self::assertSame(SecretEndpoints::RETYPE, $refused->getMessage());
        }

        self::assertSame($cipher, $this->storedTree()['giphy']['apiKeyCipher']);
        self::assertSame('', $this->store->load()->giphy()->searchUrl());
    }

    public function testTheMaskWithNothingStoredStoresNothing(): void
    {
        $settings = $this->store->save(['giphy' => ['apiKey' => '********']]);

        self::assertArrayNotHasKey('apiKeyCipher', $this->storedTree()['giphy']);
        self::assertFalse($settings->giphy()->apiKey()->hasValue());
    }

    public function testAnEmptyOrMissingSecretClearsIt(): void
    {
        $this->store->save(['translation' => ['apiKey' => self::KEY], 'captcha' => ['secretKey' => 'captcha-secret']]);

        $settings = $this->store->save(['translation' => ['apiKey' => ''], 'captcha' => ['provider' => 'turnstile']]);

        self::assertSame(['translation' => [], 'captcha' => ['provider' => 'turnstile']], $this->storedTree());
        self::assertFalse($settings->secret('translation', 'apiKey')->hasValue());
        self::assertFalse($settings->captcha()->secretKey()->hasValue());
    }

    public function testANewSecretReplacesTheStoredOne(): void
    {
        $this->store->save(['translation' => ['apiKey' => 'old']]);
        $this->store->save(['translation' => ['apiKey' => 'new']]);

        self::assertSame('new', $this->store->load()->secret('translation', 'apiKey')->reveal());
    }

    public function testEncryptsTheLanguageKeyTheOriginalLeftInPlainText(): void
    {
        $this->store->save(['language' => ['enabled' => true, 'apiKey' => 'detect-key', 'default' => 'es']]);

        self::assertArrayHasKey('apiKeyCipher', $this->storedTree()['language']);
        self::assertSame('********', $this->store->load()->module('language')['apiKey']);
        self::assertSame('es', $this->store->load()->module('language')['default']);
    }

    public function testNeverStoresCiphersSentByTheClient(): void
    {
        $this->store->save(['giphy' => ['apiKey' => 'giphy-key']]);
        $cipher = $this->storedTree()['giphy']['apiKeyCipher'];

        $this->store->save(['giphy' => ['apiKey' => '', 'apiKeyCipher' => $cipher]]);

        self::assertArrayNotHasKey('apiKeyCipher', $this->storedTree()['giphy']);
    }

    public function testDropsDiscardedModulesKeysAndLegacyKeys(): void
    {
        $this->store->save([
            'modeDiscovery' => true,
            'login' => ['queloraSession' => true, 'jwtSecret' => 'jwt'],
            'cors' => ['enabled' => true, 'allowedOrigins' => ['https://evil.example']],
            'geolocation' => ['enabled' => false, 'provider' => 'DLA', 'apiKey' => 'geo'],
            'captcha' => ['credentialsJson' => '{"k":"v"}', 'projectID' => 'p', 'siteKey' => 's'],
        ]);

        self::assertSame(['captcha' => ['siteKey' => 's']], $this->storedTree());
        $browser = $this->store->load()->forBrowser();
        self::assertSame(SiteDefaults::MODULES['login'], $browser['login']);
        self::assertSame(SiteDefaults::MODULES['cors'], $browser['cors']);
        self::assertSame('{}', $browser['captcha']['credentialsJson']);
    }

    public function testAModuleLeftOutIsResetToItsDefaults(): void
    {
        $this->store->save(['authWidget' => ['enabled' => true, 'selector' => '#login', 'position' => 'after']]);
        $this->store->save(['giphy' => []]);

        self::assertSame(SiteDefaults::MODULES['authWidget'], $this->store->load()->module('authWidget'));
    }

    public function testAnInvalidTreeSavesNothing(): void
    {
        $this->store->save(['giphy' => ['apiKey' => 'giphy-key']]);
        $before = $this->options->values[OptionNames::SETTINGS];

        try {
            $this->store->save(['giphy' => ['apiKey' => 'other'], 'captcha' => ['provider' => 'hcaptcha']]);
            self::fail('The invalid tree was accepted.');
        } catch (InvalidSettings $e) {
            self::assertSame('captcha.provider must be either "turnstile" or "recaptcha"', $e->getMessage());
        }

        self::assertSame($before, $this->options->values[OptionNames::SETTINGS]);
    }

    public function testRejectsASecretThatIsNotAString(): void
    {
        $this->expectException(InvalidSettings::class);
        $this->expectExceptionMessage('Text to encrypt must be a non-empty string');
        $this->store->save(['translation' => ['apiKey' => 12345]]);
    }

    public function testASecretThatCannotBeDecryptedIsAskedForAgain(): void
    {
        $this->store->save(['translation' => ['apiKey' => self::KEY], 'giphy' => ['apiKey' => 'giphy-key']]);
        // The salts were rotated: the key changes.
        $this->keys->key = EncryptionKey::fromAuthSalt('new salt');

        $settings = $this->store->load();

        self::assertSame('', $settings->forBrowser()['translation']['apiKey']);
        self::assertSame(['translation.apiKey', 'giphy.apiKey'], $settings->unreadableSecrets());
        self::assertFalse($settings->secretFlags()['translation.apiKey']);
        self::assertSame('Google Translate', $settings->translation()->provider(), 'The rest still reads.');

        $this->expectException(UndecryptableSecret::class);
        $settings->translation()->apiKey();
    }

    public function testReportsWhichSecretsAreStored(): void
    {
        $settings = $this->store->save([
            'captcha' => ['secretKey' => 'captcha-secret'],
            'toxicity' => ['providerDetails' => ['Custom' => ['apiKey' => 'custom-key']]],
        ]);

        $flags = $settings->secretFlags();
        self::assertTrue($flags['captcha.secretKey']);
        self::assertTrue($flags['toxicity.providerDetails.Custom.apiKey']);
        self::assertFalse($flags['toxicity.providerDetails.Perspective.apiKey']);
        self::assertFalse($flags['moderation.apiKey']);
        self::assertSame([], $settings->unreadableSecrets());
    }

    public function testIgnoresAPlaintextSecretWrittenAroundTheStore(): void
    {
        $this->options->set(OptionNames::SETTINGS, '{"giphy":{"apiKey":"leaked"}}', true);

        $settings = $this->store->load();

        self::assertSame('', $settings->forBrowser()['giphy']['apiKey']);
        self::assertFalse($settings->giphy()->apiKey()->hasValue());
    }

    public function testSectionsReadTypedValuesWithDefaults(): void
    {
        $settings = $this->store->save([
            'moderation' => [
                'enabled' => true,
                'provider' => 'Gemini',
                'prompt' => 'Check {text}',
                'configJson' => ['model' => 'm'],
            ],
            'toxicity' => [
                'enabled' => true,
                'provider' => 'Detoxifi',
                'thresholds' => ['insult' => 0.5, 'threat' => 1],
                'threshold' => 0.7,
                'providerDetails' => ['Detoxifi' => ['url' => 'http://detox.local/moderate']],
            ],
            'captcha' => ['enabled' => true, 'provider' => 'recaptcha', 'siteKey' => 'site', 'secretKey' => 'secret'],
        ]);

        self::assertTrue($settings->moderation()->enabled());
        self::assertSame('Gemini', $settings->moderation()->provider());
        self::assertSame('Check {text}', $settings->moderation()->prompt());
        self::assertSame(['model' => 'm'], $settings->moderation()->configJson());

        $toxicity = $settings->toxicity();
        self::assertSame('Detoxifi', $toxicity->provider());
        self::assertSame(0.5, $toxicity->thresholds()['insult']);
        self::assertSame(0.8, $toxicity->thresholds()['toxicity'], 'Defaults fill the other metrics.');
        self::assertSame(0.7, $toxicity->legacyThreshold());
        self::assertSame('http://detox.local/moderate', $toxicity->providerUrl('Detoxifi'));
        self::assertSame('', $toxicity->providerUrl('Perspective'));
        self::assertFalse($toxicity->legacyApiKey()->hasValue());

        self::assertSame('recaptcha', $settings->captcha()->provider());
        self::assertSame('site', $settings->captcha()->siteKey());
        self::assertSame('secret', $settings->captcha()->secretKey()->reveal());
        self::assertFalse($settings->giphy()->enabled());
    }

    public function testSectionsFallBackWhenAStoredValueHasTheWrongType(): void
    {
        $stored = '{"moderation":{"enabled":"yes","provider":7,"configJson":""}}';
        $this->options->set(OptionNames::SETTINGS, $stored, true);

        $moderation = $this->store->load()->moderation();

        self::assertFalse($moderation->enabled());
        self::assertSame('OpenAI', $moderation->provider());
        self::assertSame([], $moderation->configJson());
    }

    public function testTheThreadModuleKeepsTheDrawerAndADefaultBoxHeight(): void
    {
        $thread = $this->store->load()->thread();

        self::assertFalse($thread->inlineDesktop());
        self::assertSame(640, $thread->inlineMaxHeight());
        self::assertSame(['display' => 'drawer', 'inlineMaxHeight' => 640], $thread->module());
        self::assertNull($thread->forWidget(), 'The drawer: the widget gets no `thread` key (D146).');
    }

    public function testTheThreadModuleSavesTheBoxHeightAndSendsItOnlyInThePage(): void
    {
        $drawer = $this->store->saveThread(['display' => 'drawer', 'inlineMaxHeight' => 900])->thread();
        self::assertSame(900, $drawer->inlineMaxHeight(), 'Kept while the drawer is chosen.');
        self::assertNull($drawer->forWidget());

        $inline = $this->store->saveThread(['display' => 'inline_desktop', 'inlineMaxHeight' => 360])->thread();
        self::assertSame(['inlineDesktop' => true, 'inlineMaxHeight' => 360], $inline->forWidget());

        $default = $this->store->saveThread(['display' => 'inline_desktop'])->thread();
        self::assertSame(['inlineDesktop' => true, 'inlineMaxHeight' => 640], $default->forWidget());
    }

    public function testTheThreadModuleRefusesABoxHeightOutOfRange(): void
    {
        $this->store->saveThread(['display' => 'inline_desktop', 'inlineMaxHeight' => 1200]);
        $before = $this->options->values[OptionNames::SETTINGS];

        try {
            $this->store->saveThread(['display' => 'inline_desktop', 'inlineMaxHeight' => 1210]);
            self::fail('Saved a box taller than 1200 px.');
        } catch (InvalidSettings $invalid) {
            self::assertSame(
                "'inlineMaxHeight' field in thread must be an integer from 360 to 1200",
                $invalid->getMessage()
            );
        }
        self::assertSame($before, $this->options->values[OptionNames::SETTINGS], 'Nothing saved.');
    }

    public function testABoxHeightWrittenAroundTheValidatorsReadsAsTheDefault(): void
    {
        foreach ([100, 5000, '800', 700.5] as $height) {
            $stored = json_encode(['thread' => ['display' => 'inline_desktop', 'inlineMaxHeight' => $height]]);
            $this->options->set(OptionNames::SETTINGS, (string) $stored, true);

            self::assertSame(640, $this->store->load()->thread()->inlineMaxHeight(), var_export($height, true));
        }
    }

    /**
     * @return array<mixed>
     */
    private function storedTree(): array
    {
        $tree = json_decode((string) $this->options->values[OptionNames::SETTINGS], true);
        self::assertIsArray($tree);

        return $tree;
    }
}
