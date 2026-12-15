<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Settings;

use Quelora\Comments\Api\Public\WidgetConfig;
use Quelora\Comments\Domain\Identity\WordPressAuthUrls;
use Quelora\Comments\Frontend\PageConfig;
use Quelora\Comments\Frontend\WidgetAssets;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Post\EffectivePostConfig;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;

/**
 * The settings screens' round trip through S1 and S2 (specs/admin-api.md §2): what is saved is read back, secrets
 * are write-only (decision D46), and the saved settings reach the widget's configuration and every post's effective
 * configuration (decision D71).
 */
final class SettingsRoundTripTest extends AdminRoutesTestCase
{
    private const SECRET = 'plain-turnstile-secret-0001';

    public function test_what_is_saved_is_read_back(): void
    {
        $this->logIn('administrator');
        $client = $this->client();
        $client['description'] = '  My site  ';
        $client['config']['authWidget'] = ['enabled' => true, 'selector' => '#account', 'position' => 'after'];
        $client['config']['entityConfig'] = [
            'selector' => '.post',
            'entityIdAttribute' => 'data-id',
            'goTo' => true,
            'hrefAttribute' => 'data-href',
            'interactionPlacement' => ['position' => 'inside', 'relativeTo' => '.meta', 'deterministic' => false],
        ];
        $client['config']['toxicity']['thresholds']['insult'] = 0.35;
        $client['postConfig']['comments'] = ['allowGif' => true];

        $saved = $this->body($this->call('PUT', '/client/update-cid', $client));

        $this->assertTrue($saved['success']);
        $reloaded = $this->client();
        $this->assertSame('My site', $reloaded['description']);
        $this->assertSame($client['config']['authWidget'], $reloaded['config']['authWidget']);
        $this->assertSame($client['config']['entityConfig'], $reloaded['config']['entityConfig']);
        $this->assertSame(0.35, $reloaded['config']['toxicity']['thresholds']['insult']);
        $this->assertTrue($reloaded['postConfig']['comments']['allowGif']);
        $this->assertSame($reloaded['config'], $saved['client']['config'], 'S2 answers the saved client.');
        $this->assertSame($reloaded['postConfig'], $saved['client']['postConfig']);
    }

    public function test_secrets_are_never_returned_and_the_mask_keeps_them(): void
    {
        $this->logIn('administrator');
        $client = $this->client();
        $client['config']['captcha'] = [
            'enabled' => true,
            'provider' => 'turnstile',
            'siteKey' => '0x4AAAAAAAsitekey',
            'secretKey' => self::SECRET,
        ];

        $saved = $this->call('PUT', '/client/update-cid', $client);

        $this->assertStringNotContainsString(self::SECRET, (string) wp_json_encode($saved->get_data()));
        $this->assertStringNotContainsString(self::SECRET, (string) get_option(OptionNames::SETTINGS));
        $this->assertSame(Secret::MASK, $this->body($saved)['client']['config']['captcha']['secretKey']);
        $this->assertSame(Secret::MASK, $this->client()['config']['captcha']['secretKey']);
        $this->assertSame(self::SECRET, $this->stored()->load()->secret('captcha', 'secretKey')->reveal());

        // The screen sends back what it received.
        $this->call('PUT', '/client/update-cid', $this->client());
        $this->assertSame(self::SECRET, $this->stored()->load()->secret('captcha', 'secretKey')->reveal());

        $client = $this->client();
        $client['config']['captcha']['enabled'] = false;
        $client['config']['captcha']['secretKey'] = '';
        $this->call('PUT', '/client/update-cid', $client);
        $this->assertFalse($this->stored()->load()->secret('captcha', 'secretKey')->hasValue(), '"" clears it.');
        $this->assertSame('', $this->client()['config']['captcha']['secretKey']);
    }

    public function test_saved_settings_reach_the_widget_configuration(): void
    {
        $this->logIn('administrator');
        $before = $this->widget();
        $client = $this->client();
        $client['config']['captcha'] = [
            'enabled' => true,
            'provider' => 'turnstile',
            'siteKey' => '0x4AAAAAAAsitekey',
            'secretKey' => self::SECRET,
        ];
        $client['config']['authWidget'] = ['enabled' => true, 'selector' => '#account', 'position' => 'before'];
        $client['config']['entityConfig'] = [
            'selector' => '.post',
            'entityIdAttribute' => 'data-id',
            'goTo' => false,
            'hrefAttribute' => 'href',
            'interactionPlacement' => ['position' => 'after', 'relativeTo' => '.meta', 'deterministic' => false],
        ];

        $this->call('PUT', '/client/update-cid', $client);

        $after = $this->widget();
        $this->assertSame(
            ['enabled' => true, 'provider' => 'turnstile', 'siteKey' => '0x4AAAAAAAsitekey'],
            $after['captcha']
        );
        $this->assertSame($client['config']['authWidget'], $after['authWidget']);
        $this->assertSame('.post', $after['entityConfig']['selector']);
        $this->assertFalse($after['entityConfig']['interactionPlacement']['deterministic']);
        $this->assertNotSame($before['configVersion'], $after['configVersion'], 'Cached pages drop the old one.');
        $this->assertStringNotContainsString(self::SECRET, (string) wp_json_encode($after));
    }

    public function test_the_gif_switch_and_key_reach_the_widget_configuration_without_the_key(): void
    {
        $this->logIn('administrator');
        $this->assertFalse($this->widget()['comments']['allowGif']);
        $client = $this->client();
        // Settings → GIF: the switch is a post default, the key is in the giphy module.
        $client['postConfig']['comments']['allowGif'] = true;
        $client['config']['giphy']['apiKey'] = 'synthetic-giphy-key-0001';

        $this->call('PUT', '/client/update-cid', $client);

        $widget = $this->widget();
        $this->assertTrue($widget['comments']['allowGif']);
        $this->assertStringNotContainsString('synthetic-giphy-key-0001', (string) wp_json_encode($widget));
        $this->assertSame(Secret::MASK, $this->client()['config']['giphy']['apiKey']);

        $client = $this->client();
        $client['config']['giphy']['apiKey'] = '';
        $this->call('PUT', '/client/update-cid', $client);
        $this->assertFalse($this->widget()['comments']['allowGif'], 'Without a key the routes would answer 503.');
    }

    public function test_saved_post_defaults_reach_every_post_that_does_not_override_them(): void
    {
        $this->logIn('administrator');
        $client = $this->client();
        $client['postConfig']['interaction']['allow_likes'] = false;
        $client['postConfig']['limits']['comment_text'] = 500;
        $client['postConfig']['comments']['allowGif'] = true;

        $this->call('PUT', '/client/update-cid', $client);

        $site = (new SitePostConfigStore(new WordPressOptionStore()))->current();
        $untouched = EffectivePostConfig::resolve($site, []);
        $overriding = EffectivePostConfig::resolve($site, ['interaction' => ['allow_likes' => true]]);
        $this->assertFalse($untouched['interaction']['allow_likes']);
        $this->assertSame(500, $untouched['limits']['comment_text']);
        $this->assertTrue($overriding['interaction']['allow_likes'], 'The post override wins.');
        $this->assertSame(500, $overriding['limits']['comment_text']);

        // Defect D1: the general post-settings dialog sends a few sections only; the others stay.
        $partial = $this->client();
        $partial['postConfig'] = [
            'interaction' => $partial['postConfig']['interaction'],
            'limits' => ['reply_text' => 300],
        ];
        $this->call('PUT', '/client/update-cid', $partial);
        $postConfig = $this->client()['postConfig'];
        $this->assertTrue($postConfig['comments']['allowGif']);
        $this->assertSame(500, $postConfig['limits']['comment_text']);
        $this->assertSame(300, $postConfig['limits']['reply_text']);
    }

    public function test_auto_translate_is_a_comment_default_and_the_keys_stay_on_the_server(): void
    {
        $this->logIn('administrator');
        $client = $this->client();
        $this->assertArrayNotHasKey('language', $client['postConfig'], 'Never saved: the Post.config default applies.');
        // The comment defaults form sends its sections, `language` with its form defaults included (decision D83);
        // Settings → Translation the providers.
        $client['postConfig']['language'] = ['post_language' => 'en', 'auto_translate' => true];
        $client['config']['translation'] = [
            'enabled' => true,
            'provider' => 'Google Translate',
            'apiKey' => 'synthetic-google-key-0001',
            'configJson' => '',
        ];
        $client['config']['language'] = [
            'enabled' => true,
            'provider' => 'Detect Language API',
            'apiKey' => 'synthetic-detectlanguage-key-0001',
        ];

        $this->call('PUT', '/client/update-cid', $client);

        $reloaded = $this->client();
        $this->assertTrue($reloaded['postConfig']['language']['auto_translate']);
        $this->assertSame('en', $reloaded['postConfig']['language']['post_language']);
        $this->assertSame(Secret::MASK, $reloaded['config']['translation']['apiKey']);
        $this->assertSame(Secret::MASK, $reloaded['config']['language']['apiKey']);
        $site = (new SitePostConfigStore(new WordPressOptionStore()))->current();
        $this->assertTrue(EffectivePostConfig::resolve($site, [])['language']['auto_translate']);
        $off = EffectivePostConfig::resolve($site, ['language' => ['auto_translate' => false]]);
        $this->assertFalse($off['language']['auto_translate'], 'A post may still turn it off.');
        $widget = (string) wp_json_encode($this->widget());
        $this->assertStringNotContainsString('synthetic-google-key-0001', $widget);
        $this->assertStringNotContainsString('synthetic-detectlanguage-key-0001', $widget);

        $client = $this->client();
        $client['postConfig']['language']['auto_translate'] = false;
        $this->call('PUT', '/client/update-cid', $client);
        $this->assertFalse($this->client()['postConfig']['language']['auto_translate']);
        $this->assertTrue($this->stored()->load()->translation()->apiKey()->hasValue(), 'The mask kept the key.');
    }

    public function test_the_description_follows_the_site_title_until_one_is_saved(): void
    {
        $this->logIn('administrator');
        update_option('blogname', 'Tom & Jerry\'s ' . str_repeat('very ', 12) . 'long title');

        $description = $this->client()['description'];

        $this->assertSame(50, strlen($description));
        $this->assertStringStartsWith('Tom & Jerry\'s very', $description, 'Plain text, not HTML.');

        update_option('blogname', '');
        $this->assertSame(wp_parse_url(home_url(), PHP_URL_HOST), $this->client()['description']);

        // D53: one character is enough.
        $client = $this->client();
        $client['description'] = 'Q';
        $this->assertSame(200, $this->call('PUT', '/client/update-cid', $client)->get_status());
        $this->assertSame('Q', $this->client()['description']);
    }

    public function test_invalid_input_is_refused_and_saves_nothing(): void
    {
        $this->logIn('administrator');
        $client = $this->client();

        $client['description'] = str_repeat('a', 51);
        $this->assertRefusal('Description cannot exceed 50 characters', $client);

        $client['description'] = '<b></b>';
        $this->assertRefusal('Valid description is required', $client);

        $client = $this->client();
        $client['config']['authWidget'] = ['enabled' => true, 'selector' => '', 'position' => 'inside'];
        $this->assertRefusal(
            'authWidget selector must be a non-empty string with max length 100 when enabled',
            $client
        );

        $client = $this->client();
        $client['postConfig']['visibility'] = 'nobody';
        $this->assertRefusal('Invalid value for visibility: nobody', $client);

        $client = $this->client();
        $client['config'] = 'aa00:bb11';
        $this->assertRefusal("Configuration for 'config' must be an object", $client);

        $this->assertFalse(get_option(OptionNames::SETTINGS));
        $this->assertFalse(get_option(OptionNames::POST_CONFIG));
        $this->assertFalse(get_option(OptionNames::DESCRIPTION));
    }

    public function test_a_stored_key_needs_typing_again_for_a_new_url(): void
    {
        // Finding S-12: the mask keeps a stored key only while the URLs it is sent to stay as they are.
        $this->logIn('administrator');
        $client = $this->client();
        $client['config']['toxicity']['providerDetails']['Detoxifi'] = [
            'apiKey' => 'synthetic-detoxifi-key',
            'url' => 'http://detoxify.internal.test/moderate',
        ];
        $client['config']['giphy']['apiKey'] = 'synthetic-giphy-key-0005';
        $this->assertSame(200, $this->call('PUT', '/client/update-cid', $client)->get_status());
        $saved = (string) get_option(OptionNames::SETTINGS);

        $toxicity = $this->client();
        $toxicity['config']['toxicity']['providerDetails']['Detoxifi']['url'] = 'http://elsewhere.internal.test/';
        $this->assertRefusal('Enter the API key again to use it with a new URL.', $toxicity);
        $giphy = $this->client();
        $giphy['config']['giphy']['searchUrl'] = 'https://gifs.elsewhere.example.test/search';
        $this->assertRefusal('Enter the API key again to use it with a new URL.', $giphy);
        $this->assertSame($saved, (string) get_option(OptionNames::SETTINGS), 'Nothing is saved.');

        // Unchanged URLs keep the key; a new URL with the key typed again is saved.
        $this->assertSame(200, $this->call('PUT', '/client/update-cid', $this->client())->get_status());
        $typed = $this->client();
        $typed['config']['toxicity']['providerDetails']['Detoxifi'] = [
            'apiKey' => 'synthetic-detoxifi-key-2',
            'url' => 'http://elsewhere.internal.test/',
        ];
        $this->assertSame(200, $this->call('PUT', '/client/update-cid', $typed)->get_status());
        $this->assertSame(
            'synthetic-detoxifi-key-2',
            $this->stored()->load()->secret('toxicity', 'providerDetails', 'Detoxifi', 'apiKey')->reveal()
        );
        $this->assertSame('synthetic-giphy-key-0005', $this->stored()->load()->secret('giphy', 'apiKey')->reveal());
    }

    /**
     * Asserts that S2 refuses a client with a 400 and the message.
     *
     * @param array<string, mixed> $client
     */
    private function assertRefusal(string $message, array $client): void
    {
        $response = $this->call('PUT', '/client/update-cid', $client);

        $this->assertSame(400, $response->get_status(), $message);
        $this->assertSame(['success' => false, 'error' => $message], $response->get_data());
    }

    /**
     * The site's client as S1 returns it, as the screens send it back to S2.
     *
     * @return array<string, mixed>
     */
    private function client(): array
    {
        $response = $this->call('GET', '/user/clients');
        $this->assertSame(200, $response->get_status());

        return $this->body($response)['clients'][0];
    }

    /**
     * The site configuration's store.
     */
    private function stored(): SiteSettingsStore
    {
        return new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource()));
    }

    /**
     * `QUELORA_CONFIG.bootstrapConfig`, the widget configuration the page prints.
     *
     * @return array<string, mixed>
     */
    private function widget(): array
    {
        $options = new WordPressOptionStore();
        $config = new PageConfig(
            new ClientId($options),
            new WidgetConfig(
                $this->stored(),
                new SitePostConfigStore($options),
                new WordPressAuthUrls(),
                '9.9.9-test'
            ),
            new WidgetAssets(QUELORA_COMMENTS_FILE, '9.9.9-test')
        );

        return (array) json_decode((string) wp_json_encode($config->widget()['bootstrapConfig']), true);
    }
}
