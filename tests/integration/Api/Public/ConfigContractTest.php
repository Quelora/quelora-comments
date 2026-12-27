<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public;

use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Contract\Harness\ContractAssert;
use Quelora\Comments\Tests\Contract\Harness\Fixture;
use Quelora\Comments\Tests\Contract\Harness\RestDispatcher;
use Quelora\Comments\Tests\Integration\Integrations\AiClient\FakeAiProvider;
use stdClass;

/**
 * `GET /config` (specs/public-api.md §3, widget-integration.md §5.2) against the golden fixtures.
 *
 * The recording is the cloud's answer for a cloud tenant. The plugin's answer differs where a decision says so, and
 * each difference is applied to the expected body below, with its reason; everything else must match.
 */
final class ConfigContractTest extends PublicRoutesTestCase
{
    /**
     * Every secret slot of the settings, each with a distinct plaintext.
     */
    private const SECRETS = [
        'moderation' => ['enabled' => true, 'provider' => 'OpenAI', 'apiKey' => 'plain-moderation-0001'],
        'translation' => ['apiKey' => 'plain-translation-0002'],
        'language' => ['enabled' => true, 'provider' => 'Detect Language API', 'apiKey' => 'plain-language-0003'],
        'toxicity' => [
            'apiKey' => 'plain-toxicity-0004',
            'providerDetails' => [
                'Perspective' => ['apiKey' => 'plain-perspective-0005'],
                'Detoxifi' => ['apiKey' => 'plain-detoxifi-0006'],
            ],
        ],
        'captcha' => [
            'enabled' => true,
            'provider' => 'turnstile',
            'siteKey' => '0x4AAAAAAAsitekey',
            'secretKey' => 'plain-captcha-0007',
        ],
        'giphy' => ['apiKey' => 'plain-giphy-0008'],
    ];

    public function test_config_answers_as_recorded_with_the_documented_differences(): void
    {
        // The recorded tenant's placement settings.
        $this->settings()->save([
            'authWidget' => ['enabled' => true, 'selector' => '#my-nav-actions', 'position' => 'inside'],
            'entityConfig' => [
                'selector' => '.news-card',
                'entityIdAttribute' => 'data-entity',
                'interactionPlacement' => [
                    'position' => 'after',
                    'relativeTo' => '.news-meta',
                    'deterministic' => false,
                ],
            ],
        ]);
        $fixture = $this->fixture('config/ok');

        $response = (new RestDispatcher())->dispatch($fixture, [], ['X-Client-Id' => self::CLIENT_ID]);

        $this->assertMatchesRegularExpression('/^9\.9\.9-test-[0-9a-f]{8}$/', $response->body->configVersion);
        $expected = $fixture->responseBody;
        // D1: the widget runs in external-session mode and sends visitors to the WordPress screens.
        $expected->login = (object) [
            'queloraSession' => false,
            'providers' => [],
            'baseUrl' => '',
            'loginUrl' => wp_login_url(),
            'logoutUrl' => wp_login_url() . '?action=logout',
            'providerDetails' => new stdClass(),
            // D89: the profile form links to the WordPress profile screen instead of its password section.
            'profileUrl' => admin_url('profile.php'),
        ];
        // D48: no geolocation.
        $expected->geolocation = (object) ['enabled' => false, 'provider' => 'none', 'apiKey' => ''];
        // Port note of §3: the widget never reads `language`, and the stored module holds an API key.
        $expected->language = new stdClass();
        // D17: the stored module is merged with the plugin's defaults, so the widget gets every key explicitly.
        $expected->entityConfig->goTo = false;
        $expected->entityConfig->hrefAttribute = 'href';
        $expected->entityConfig->interactionPlacement->deterministic = false;
        // Off values written out (D35: no audio comments; GIFs need the switch and a key), as §3 recommends, and
        // D89: no microphone (browser dictation) either.
        $expected->audio = (object) [
            'enable_mic_transcription' => false,
            'save_comment_audio' => false,
            'show_mic_button' => false,
        ];
        $expected->comments = (object) ['allowGif' => false];
        // The community build's notification store (widget-integration.md §5.2); the cloud tenant listed none.
        $expected->plugins->worker = [
            (object) ['name' => 'ActivitiesWorkerDB', 'path' => './modules/notifications/activitiesWorker.db.js'],
        ];
        // D89: feature switches the cloud does not send (absent keeps the full widget). Following follows the
        // administrator's switch, on by default; the plugin turns off what it does not offer: follow suggestions,
        // "Notify new posts", the password change and "Remember my session", which belong to the WordPress account
        // and session.
        $expected->followers = (object) ['enabled' => true, 'suggestions' => false];
        $expected->notifications = (object) ['newPosts' => false];
        $expected->profile = (object) ['allowPasswordChange' => false, 'rememberSession' => false];
        // D133: the embed providers and code highlighting (Settings → Embeds and code) with their defaults; the
        // widget renders comments as before without the key (W23).
        $expected->richContent = (object) [
            'embeds' => (object) [
                'youtube' => true,
                'vimeo' => true,
                'spotify' => true,
                'soundcloud' => true,
                'tiktok' => false,
            ],
            'codeHighlighting' => true,
        ];
        // D143: a longer timeout and one retry for a PHP host; the cloud sends no `network` (widget defaults).
        $expected->network = (object) ['timeoutMs' => 15000, 'attempts' => 2];
        // D144: moderation from the thread, on while AI moderation is off; the cloud sends no `moderation` (off).
        $expected->moderation = (object) ['frontend' => true];
        // Stage 11.3 (plan specs/audio-comments.md §3.1): the site's audio settings, off by default, with its longest
        // recording and bitrate, which the cloud's off object leaves out.
        $expected->audio->max_recording_seconds = 60;
        $expected->audio->bitrate = 16000;
        // W5: lets a page drop a cached config when the settings change.
        $expected->configVersion = $response->body->configVersion;

        ContractAssert::matches($fixture, $response);
    }

    public function test_an_unsaved_site_gets_the_deterministic_placement(): void
    {
        $body = $this->config();

        $this->assertSame('article', $body['entityConfig']['selector']);
        $this->assertTrue($body['entityConfig']['interactionPlacement']['deterministic'], 'D17');
        $this->assertSame(['enabled' => false, 'selector' => '', 'position' => 'inside'], $body['authWidget']);
        $this->assertSame(['enabled' => false, 'provider' => 'turnstile', 'siteKey' => ''], $body['captcha']);
    }

    public function test_the_registration_link_is_sent_only_while_visitors_may_register(): void
    {
        $this->allowRegistration(false);
        $this->assertArrayNotHasKey('registerUrl', $this->config()['login']);

        $this->allowRegistration(true);
        $this->assertSame(wp_registration_url(), $this->config()['login']['registerUrl']);
    }

    public function test_features_the_plugin_does_not_offer_are_switched_off(): void
    {
        $body = $this->config();

        // D89: the widget hides these instead of showing actions that answer 404 or do nothing.
        $this->assertFalse($body['followers']['suggestions']);
        // Audio comments are off until Settings → Audio turns them on (stage 11.3): no microphone, no permission asked.
        $this->assertSame(
            [
                'save_comment_audio' => false,
                'enable_mic_transcription' => false,
                'max_recording_seconds' => 60,
                'bitrate' => 16000,
                'show_mic_button' => false,
            ],
            $body['audio']
        );
        $this->assertSame(['newPosts' => false], $body['notifications']);
        $this->assertSame(['allowPasswordChange' => false, 'rememberSession' => false], $body['profile']);
        $this->assertSame(admin_url('profile.php'), $body['login']['profileUrl']);
        $this->assertNull($body['vapid']['publicKey'], 'D34: no push, so the widget hides its switch too.');
    }

    public function test_following_follows_the_administrators_switch(): void
    {
        $this->assertSame(['enabled' => true, 'suggestions' => false], $this->config()['followers'], 'On by default.');
        $before = $this->config()['configVersion'];

        $this->settings()->save(['followers' => ['enabled' => false]]);
        $off = $this->config();

        $this->assertSame(['enabled' => false, 'suggestions' => false], $off['followers']);
        $this->assertNotSame($before, $off['configVersion'], 'A cached config is dropped (W5).');

        $this->settings()->save(['followers' => ['enabled' => true]]);
        $this->assertSame(['enabled' => true, 'suggestions' => false], $this->config()['followers']);
    }

    public function test_social_accounts_are_sent_only_while_on_with_a_network(): void
    {
        $off = ['allowPasswordChange' => false, 'rememberSession' => false];
        $this->assertSame($off, $this->config()['profile'], 'Absent is off (decision D145), for a site never saved.');
        $before = $this->config()['configVersion'];

        $this->settings()->save(['profiles' => ['socialLinks' => ['enabled' => true]]]);
        $this->assertSame($off, $this->config()['profile'], 'The switch alone, without a network, is off.');

        $this->settings()->save([
            'profiles' => ['socialLinks' => ['enabled' => true, 'networks' => ['instagram' => true]]],
        ]);
        $on = $this->config();
        $this->assertSame($off + ['socialLinks' => true], $on['profile']);
        $this->assertNotSame($before, $on['configVersion'], 'A cached config is dropped (W5).');
        $this->assertStringNotContainsString('instagram', (string) wp_json_encode($on), 'The networks stay out.');

        $this->settings()->save([
            'profiles' => ['socialLinks' => ['enabled' => false, 'networks' => ['instagram' => true]]],
        ]);
        $this->assertSame($off, $this->config()['profile']);
    }

    public function test_moderation_from_the_thread_follows_the_maintainers_rule(): void
    {
        $this->assertSame(['frontend' => true], $this->config()['moderation'], 'On while AI moderation is off.');
        $before = $this->config()['configVersion'];

        // AI moderation on (turned on, on a WordPress with the AI Client): kept only by the administrator's
        // setting, off by default.
        $moderation = ['enabled' => true];
        $this->settings()->save(['moderation' => $moderation]);
        if (!FakeAiProvider::available()) {
            // A WordPress without the AI Client (before 7.0): the AI moderates nothing, so the switch stays on
            // whatever the setting.
            $this->assertSame(['frontend' => true], $this->config()['moderation']);

            return;
        }
        $off = $this->config();
        $this->assertArrayNotHasKey('moderation', $off, 'Absent = off (specs/frontend-moderation.md §3.3).');
        $this->assertNotSame($before, $off['configVersion'], 'A cached config is dropped (W5).');

        $this->settings()->save(['moderation' => $moderation + ['threadModeration' => true]]);
        $this->assertSame(['frontend' => true], $this->config()['moderation']);

        // Where WordPress's AI is turned off the AI moderates nothing: the switch is on whatever the setting.
        $this->settings()->save(['moderation' => ['threadModeration' => false] + $moderation]);
        $this->assertArrayNotHasKey('moderation', $this->config());
        add_filter('wp_supports_ai', '__return_false');
        $this->assertSame(['frontend' => true], $this->config()['moderation']);
    }

    public function test_rich_content_follows_the_administrators_settings(): void
    {
        $defaults = [
            'embeds' => [
                'youtube' => true,
                'vimeo' => true,
                'spotify' => true,
                'soundcloud' => true,
                'tiktok' => false,
            ],
            'codeHighlighting' => true,
        ];
        $this->assertSame($defaults, $this->config()['richContent'], 'The defaults (D133), for a site never saved.');
        $before = $this->config()['configVersion'];

        $this->settings()->save(['richContent' => ['embeds' => ['youtube' => false, 'tiktok' => true]]]);
        $changed = $this->config();

        $this->assertSame(
            [
                'embeds' => [
                    'youtube' => false,
                    'vimeo' => true,
                    'spotify' => true,
                    'soundcloud' => true,
                    'tiktok' => true,
                ],
                'codeHighlighting' => true,
            ],
            $changed['richContent'],
            'A provider left out takes its default.'
        );
        $this->assertNotSame($before, $changed['configVersion'], 'A cached config is dropped (W5).');

        $this->settings()->save(['richContent' => ['codeHighlighting' => false]]);
        $this->assertFalse($this->config()['richContent']['codeHighlighting']);
    }

    public function test_the_thread_in_the_page_is_sent_only_while_the_administrator_turns_it_on(): void
    {
        $this->assertArrayNotHasKey('thread', $this->config(), 'Absent is the drawer (D146), for a site never saved.');
        $before = $this->config()['configVersion'];

        $this->settings()->save(['thread' => ['display' => 'inline_desktop']]);
        $on = $this->config();
        $this->assertSame(['inlineDesktop' => true, 'inlineMaxHeight' => 640], $on['thread'], 'The default box.');
        $this->assertNotSame($before, $on['configVersion'], 'A cached config is dropped (W5).');

        $this->settings()->save(['thread' => ['display' => 'inline_desktop', 'inlineMaxHeight' => 880]]);
        $taller = $this->config();
        $this->assertSame(['inlineDesktop' => true, 'inlineMaxHeight' => 880], $taller['thread']);
        $this->assertNotSame($on['configVersion'], $taller['configVersion'], 'The height moves the version too.');

        $this->settings()->save(['thread' => ['display' => 'drawer', 'inlineMaxHeight' => 880]]);
        $this->assertArrayNotHasKey('thread', $this->config(), 'Off: the key is left out, never false.');
        $this->assertSame($before, $this->config()['configVersion']);
    }

    public function test_the_body_holds_no_secret(): void
    {
        $this->settings()->save(self::SECRETS);
        // With GIFs on, the Giphy key is what makes `allowGif` true, and still stays out.
        $this->switchGifs(true);

        $sent = $this->serve('GET', '/config');

        $this->assertSame(200, $sent['status']);
        $plaintexts = [];
        $secrets = self::SECRETS;
        array_walk_recursive($secrets, static function (mixed $value, string $key) use (&$plaintexts): void {
            if (is_string($value) && str_starts_with($value, 'plain-')) {
                $plaintexts[] = $value;
            }
        });
        $this->assertCount(8, $plaintexts);
        foreach ($plaintexts as $plaintext) {
            $this->assertStringNotContainsString($plaintext, $sent['body']);
        }
        $this->assertStringNotContainsString('Cipher', $sent['body'], 'No stored cipher either.');
        $this->assertStringNotContainsString('********', $sent['body'], 'Not even a masked secret slot.');
        $this->assertStringNotContainsString('secretKey', $sent['body']);
        // The public half of the captcha pair is what the widget needs.
        $body = json_decode($sent['body'], true);
        $this->assertSame(
            ['enabled' => true, 'provider' => 'turnstile', 'siteKey' => '0x4AAAAAAAsitekey'],
            $body['captcha']
        );
        $this->assertSame([], $body['language']);
        $this->assertSame(['allowGif' => true], $body['comments']);
    }

    public function test_gifs_are_allowed_only_with_the_switch_and_a_key(): void
    {
        $this->assertSame(['allowGif' => false], $this->config()['comments'], 'A new site has neither.');

        $this->switchGifs(true);
        $this->assertFalse($this->config()['comments']['allowGif'], 'No key: the routes would answer 503.');

        $this->settings()->save(['giphy' => ['apiKey' => 'plain-giphy-0008']]);
        $on = $this->config();
        $this->assertTrue($on['comments']['allowGif']);

        $this->switchGifs(false);
        $off = $this->config();
        $this->assertFalse($off['comments']['allowGif'], 'The administrator switched GIFs off.');
        $this->assertNotSame($on['configVersion'], $off['configVersion'], 'Cached pages drop the old config.');
    }

    public function test_classic_recaptcha_is_sent_as_the_widget_v3_provider(): void
    {
        // The plugin verifies `recaptcha` as classic v3 (D29); the widget's `recaptcha` is Enterprise (W17).
        $this->settings()->save([
            'captcha' => [
                'enabled' => true,
                'provider' => 'recaptcha',
                'siteKey' => '6LcClassicV3SiteKey',
                'secretKey' => 'plain-recaptcha-secret',
            ],
        ]);

        $sent = $this->serve('GET', '/config');

        $this->assertSame(
            ['enabled' => true, 'provider' => 'recaptcha_v3', 'siteKey' => '6LcClassicV3SiteKey'],
            json_decode($sent['body'], true)['captcha']
        );
        $this->assertStringNotContainsString('plain-recaptcha-secret', $sent['body']);
    }

    public function test_the_config_version_follows_the_settings(): void
    {
        $before = $this->config()['configVersion'];
        $this->assertSame($before, $this->config()['configVersion'], 'Stable while nothing changes.');

        $this->settings()->save(['authWidget' => ['enabled' => true, 'selector' => '#nav', 'position' => 'after']]);

        $this->assertNotSame($before, $this->config()['configVersion']);
    }

    public function test_guests_may_cache_the_config(): void
    {
        $sent = $this->serve('GET', '/config');

        $this->assertSame(200, $sent['status']);
        $this->assertSame('public, max-age=60', $sent['headers']['Cache-Control']);
        $this->assertArrayHasKey('ETag', $sent['headers']);
    }

    public function test_the_missing_client_id_case_answers_as_recorded(): void
    {
        $fixture = $this->fixture('config/missing-client-id');

        ContractAssert::matches($fixture, (new RestDispatcher())->dispatch($fixture));
    }

    /**
     * The `/config` body as the widget decodes it.
     *
     * @return array<string, mixed>
     */
    private function config(): array
    {
        $response = $this->dispatch('GET', '/config');
        $this->assertSame(200, $response->get_status());
        $body = $this->body($response);
        $this->assertIsArray($body);

        return $body;
    }

    /**
     * Opens or closes registration. On a network the network setting decides: WordPress filters the site option
     * through it (users_can_register_signup_filter).
     */
    private function allowRegistration(bool $open): void
    {
        if (is_multisite()) {
            update_site_option('registration', $open ? 'user' : 'none');
        } else {
            update_option('users_can_register', $open ? 1 : 0);
        }
    }

    /**
     * The administrator's GIF switch (Settings → GIF), a post default.
     */
    private function switchGifs(bool $on): void
    {
        (new SitePostConfigStore(new WordPressOptionStore()))->save(['comments' => ['allowGif' => $on]]);
    }

    private function settings(): SiteSettingsStore
    {
        return new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource()));
    }
}
