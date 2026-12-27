<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api;

use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\JsonOption;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Post\PostConfig;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Integrations\Captcha\CaptchaHosts;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Integration\Api\Public\Comments\CommentsTestCase;
use Quelora\Comments\Tests\Integration\Integrations\AiClient\FakeAiProvider;
use WordPress\AiClient\Providers\Http\Exception\ServerException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Every section the administrator can turn on reaches what reads it (docs/settings-wiring.md): each test saves a
 * section through the admin API as the settings screens do (S1 then S2, or P2 then P3 for a post), then calls the
 * public API the widget calls and checks that the consumer used the saved values, and that it did not before.
 *
 * The plugin's real routes and providers serve the requests; the providers' recorded answers (tests/fixtures/) are
 * served by `pre_http_request` by host, so nothing reaches the network and a request to any other host fails. The
 * language model is the one exception: it is asked through WordPress's AI Client, with a provider that lives in the
 * tests (FakeAiProvider).
 */
final class SettingsWiringTest extends CommentsTestCase
{
    private const CAPTCHA_SECRET = 'synthetic-wiring-captcha-secret';

    private const CAPTCHA_TOKEN = 'synthetic-wiring-captcha-token';

    private const GIPHY_KEY = 'synthetic-wiring-giphy-key';

    private const GIPHY_URL = 'https://gifs.example.test/v1/gifs/search';

    private const GOOGLE_KEY = 'synthetic-wiring-google-key';

    private const DETECTION_KEY = 'synthetic-wiring-detection-key';

    private const PERSPECTIVE_KEY = 'synthetic-wiring-perspective-key';

    private const PERSPECTIVE_URL = 'https://toxicity.example.test/v1/analyze';

    private const EARLIER_AI_KEY = 'synthetic-wiring-ai-key-of-an-earlier-form';

    private const AKISMET_KEY = 'synthetic-wiring-akismet-key';

    private const BLOCKED = ['message' => 'Your comment has been blocked due to inappropriate content.'];

    private const AUTH_WIDGET = ['enabled' => true, 'selector' => '#wiring-account', 'position' => 'after'];

    /** @var list<array{url: string, args: array<string, mixed>}> */
    private array $requests = [];

    /**
     * Answers by host: the HTTP status and the body.
     *
     * @var array<string, array{int, string}>
     */
    private array $answers = [];

    private int $admin = 0;

    private string $log = '';

    private string $previousLog = '';

    public function set_up(): void
    {
        parent::set_up();
        add_filter('pre_http_request', [$this, 'answerProvider'], 10, 3);
        // The recorded captcha answers name the synthetic host `example.test` (finding S-18).
        add_filter(CaptchaHosts::FILTER, static fn (array $hosts): array => [...$hosts, 'example.test']);
        // Providers log their failures; the tests read the answers, not the log.
        $this->log = (string) tempnam(sys_get_temp_dir(), 'qlc-wiring-log');
        $this->previousLog = (string) ini_set('error_log', $this->log);
        $this->admin = self::factory()->user->create(['role' => 'administrator']);
        // The captcha check the plugin builds, which reads the saved settings on each request.
        $this->captcha = Plugin::captcha($this->store());
        $this->newRequest();
    }

    public function tear_down(): void
    {
        FakeAiProvider::reset();
        ini_set('error_log', $this->previousLog);
        if (is_file($this->log)) {
            unlink($this->log);
        }
        parent::tear_down();
    }

    /**
     * The `pre_http_request` filter: records the request and answers with the host's prepared answer.
     *
     * @param false|array<string, mixed>|WP_Error $preempt
     * @param array<string, mixed>                $args
     * @return array<string, mixed>|WP_Error
     */
    public function answerProvider(mixed $preempt, array $args, string $url): array|WP_Error
    {
        $this->requests[] = ['url' => $url, 'args' => $args];
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        if (!isset($this->answers[$host])) {
            return new WP_Error('http_request_failed', 'No answer prepared for ' . $host . '.');
        }
        [$status, $body] = $this->answers[$host];

        return [
            'headers' => ['content-type' => 'application/json; charset=UTF-8'],
            'body' => $body,
            'response' => ['code' => $status, 'message' => get_status_header_desc($status)],
            'cookies' => [],
            'filename' => null,
        ];
    }

    public function test_captcha_reaches_the_widget_configuration_and_the_verifier(): void
    {
        $this->answer('challenges.cloudflare.com', 'captcha/turnstile-success.json');
        $this->assertFalse($this->widget()['captcha']['enabled']);
        $this->assertSame(201, $this->create('Before the captcha', null)->get_status());

        $this->saveSettings(static function (array $client): array {
            $client['config']['captcha'] = [
                'enabled' => true,
                'provider' => 'turnstile',
                'siteKey' => '0x4AAAAAAAwiring',
                'secretKey' => self::CAPTCHA_SECRET,
            ];

            return $client;
        });

        $this->assertSame(
            ['enabled' => true, 'provider' => 'turnstile', 'siteKey' => '0x4AAAAAAAwiring'],
            $this->widget()['captcha']
        );
        $this->assertSame(400, $this->create('Without a token', null)->get_status());
        $this->assertSame([], $this->requests);
        $this->assertSame(201, $this->create('With a token')->get_status());
        $this->assertCount(1, $this->requests);
        $this->assertSame('https://challenges.cloudflare.com/turnstile/v0/siteverify', $this->requests[0]['url']);
        parse_str((string) $this->requests[0]['args']['body'], $fields);
        $this->assertSame(self::CAPTCHA_SECRET, $fields['secret'] ?? null);
        $this->assertSame(self::CAPTCHA_TOKEN, $fields['response'] ?? null);
    }

    public function test_the_gif_switch_and_key_reach_the_widget_configuration_and_the_gif_routes(): void
    {
        $this->answer('gifs.example.test', 'giphy/search-full.json');
        $this->assertFalse($this->widget()['comments']['allowGif']);
        $this->assertSame(403, $this->dispatch('GET', '/giphy/search?q=cat')->get_status(), 'The switch is off.');

        $this->saveSettings(static function (array $client): array {
            $client['postConfig']['comments']['allowGif'] = true;

            return $client;
        });
        $this->assertFalse($this->widget()['comments']['allowGif'], 'No key yet: the GIF routes would answer 503.');

        $this->saveSettings(static function (array $client): array {
            $client['config']['giphy']['apiKey'] = self::GIPHY_KEY;
            $client['config']['giphy']['searchUrl'] = self::GIPHY_URL;

            return $client;
        });

        $this->assertTrue($this->widget()['comments']['allowGif']);
        $this->assertSame(200, $this->dispatch('GET', '/giphy/search?q=cat')->get_status());
        $this->assertCount(1, $this->requests);
        $this->assertStringStartsWith(self::GIPHY_URL . '?api_key=' . self::GIPHY_KEY . '&', $this->requests[0]['url']);
    }

    public function test_translation_reaches_the_translate_route_and_the_posts_configuration(): void
    {
        $this->answer('translation.googleapis.com', 'translation/google-translate.json');
        $this->saveSettings(static function (array $client): array {
            $client['postConfig']['language'] = ['post_language' => 'en', 'auto_translate' => true];

            return $client;
        });
        $this->assertFalse(
            $this->postsConfig()[$this->post->entity]['language']['auto_translate'],
            'Without a provider the widget offers no translation.'
        );
        $this->assertSame(503, $this->translate()->get_status());

        $this->saveSettings(static function (array $client): array {
            $client['config']['translation'] = [
                'enabled' => true,
                'provider' => 'Google Translate',
                'apiKey' => self::GOOGLE_KEY,
            ];

            return $client;
        });

        $this->assertTrue($this->postsConfig()[$this->post->entity]['language']['auto_translate']);
        $response = $this->translate();
        $this->assertSame(200, $response->get_status());
        $this->assertSame(['translation' => 'Un comentario sintético sobre el artículo.'], $this->body($response));
        $this->assertCount(1, $this->requests);
        $this->assertSame('https://translation.googleapis.com/language/translate/v2', $this->requests[0]['url']);
        $this->assertSame(self::GOOGLE_KEY, $this->requests[0]['args']['headers']['X-Goog-Api-Key']);
    }

    public function test_language_detection_reaches_the_pipeline(): void
    {
        $this->answer('ws.detectlanguage.com', 'translation/detectlanguage.json');
        $this->saveSettings(static function (array $client): array {
            $client['postConfig']['language'] = ['post_language' => 'en', 'auto_translate' => true];

            return $client;
        });
        $this->assertSame('es', $this->body($this->create('Un texte synthétique'))['comment']['language']);
        $this->assertSame([], $this->requests);

        $this->saveSettings(static function (array $client): array {
            $client['config']['language'] = [
                'enabled' => true,
                'provider' => 'Detect Language API',
                'apiKey' => self::DETECTION_KEY,
            ];

            return $client;
        });

        $response = $this->create('Un autre texte synthétique');
        $this->assertSame(201, $response->get_status());
        $this->assertSame('fr', $this->body($response)['comment']['language']);
        $this->assertCount(1, $this->requests);
        $this->assertSame('https://ws.detectlanguage.com/v3/detect', $this->requests[0]['url']);
        $this->assertSame('Bearer ' . self::DETECTION_KEY, $this->requests[0]['args']['headers']['Authorization']);
    }

    public function test_toxicity_reaches_the_pipeline(): void
    {
        $this->answer('toxicity.example.test', 'toxicity/perspective-toxic.json');
        $this->assertSame(201, $this->create('Scored by nobody')->get_status());
        $this->assertSame([], $this->requests);

        $this->saveSettings(static function (array $client): array {
            $client['config']['toxicity']['enabled'] = true;
            $client['config']['toxicity']['provider'] = 'Perspective';
            $client['config']['toxicity']['providerDetails']['Perspective'] = [
                'apiKey' => self::PERSPECTIVE_KEY,
                'url' => self::PERSPECTIVE_URL,
            ];

            return $client;
        });

        $refused = $this->create('A synthetic rude text');
        $this->assertSame(500, $refused->get_status());
        $this->assertSame(self::BLOCKED, $this->body($refused));
        $this->assertCount(1, $this->requests);
        $this->assertSame(self::PERSPECTIVE_URL, $this->requests[0]['url']);
        $this->assertSame(self::PERSPECTIVE_KEY, $this->requests[0]['args']['headers']['x-goog-api-key']);

        // The thresholds: the same scores (toxicity 0.92, insult 0.88) pass under higher ones.
        $this->saveSettings(static function (array $client): array {
            foreach (array_keys($client['config']['toxicity']['thresholds']) as $metric) {
                $client['config']['toxicity']['thresholds'][$metric] = 0.95;
            }

            return $client;
        });
        $this->assertSame(201, $this->create('A synthetic rude text')->get_status());
        $this->assertCount(2, $this->requests);

        // The comment defaults' switch.
        $this->saveSettings(static function (array $client): array {
            $client['postConfig']['moderation']['enable_toxicity_filter'] = false;

            return $client;
        });
        $this->assertSame(201, $this->create('Not scored again')->get_status());
        $this->assertCount(2, $this->requests);
    }

    public function test_moderation_reaches_the_pipeline(): void
    {
        if (!FakeAiProvider::available()) {
            $this->markTestSkipped(FakeAiProvider::ABSENT);
        }
        // The model of a provider that lives in the tests, asked through WordPress's AI Client.
        FakeAiProvider::answers('{"verdict":"Comment Rejected","reason":"The comment insults another reader."}');
        $this->saveSettings(static function (array $client): array {
            $client['config']['moderation'] = [
                'enabled' => true,
                // A provider and a key, as an earlier version's form sent them: they choose and reach nothing.
                'provider' => 'OpenAI',
                'apiKey' => self::EARLIER_AI_KEY,
                'prompt' => 'Site rules for "{text}".',
                'configJson' => ['model' => FakeAiProvider::OTHER_MODEL, 'max_tokens' => 300, 'timeout' => 4000],
                'failClosed' => false,
            ];

            return $client;
        });
        $stored = (new JsonOption(new WordPressOptionStore(), OptionNames::SETTINGS))->read()['moderation'];
        $this->assertSame('Site rules for "{text}".', $stored['prompt']);
        $this->assertStringNotContainsString('apiKey', (string) wp_json_encode($stored), 'No AI key is stored.');
        // The comment defaults leave the language model off (the dashboard's default).
        $this->assertSame(201, $this->create('Not reviewed')->get_status());
        $this->assertSame([], FakeAiProvider::$requests);

        $this->saveSettings(static function (array $client): array {
            $client['postConfig']['moderation']['enable_content_moderation'] = true;
            $client['postConfig']['moderation']['moderation_prompt'] = 'No links.';

            return $client;
        });

        $refused = $this->create('A synthetic insult');
        $this->assertSame(500, $refused->get_status());
        $this->assertSame(['message' => 'The comment insults another reader.'], $this->body($refused));
        $this->assertCount(1, FakeAiProvider::$requests);
        $request = FakeAiProvider::$requests[0];
        $this->assertSame(4.0, $request['timeout']);
        $this->assertSame(300, $request['maxTokens']);
        $this->assertSame(FakeAiProvider::OTHER_MODEL, $request['model']);
        $this->assertStringStartsWith('Site rules for "A synthetic insult".', $request['prompt']);
        $this->assertStringEndsWith('No links.', $request['prompt']);
        $this->assertSame([], $this->requests, 'The plugin contacts no AI service of its own.');

        // Fail closed: a provider without a verdict refuses the comment only when the switch is on.
        FakeAiProvider::answers(new ServerException('Internal error', 500));
        $this->assertSame(201, $this->create('No verdict, accepted')->get_status());
        $this->saveSettings(static function (array $client): array {
            $client['config']['moderation']['failClosed'] = true;

            return $client;
        });
        $closed = $this->create('No verdict, refused');
        $this->assertSame(500, $closed->get_status());
        $this->assertSame(['message' => 'Error analyzing moderation'], $this->body($closed));

        // Without a provider set up nothing can answer: the comment passes unchecked, even failing closed.
        FakeAiProvider::$configured = false;
        $this->assertSame(201, $this->create('Nobody to ask')->get_status());
    }

    public function test_akismet_reaches_the_spam_filter(): void
    {
        $this->answerRaw('rest.akismet.com', 'true');
        $this->assertSame(201, $this->create('Checked by nobody')->get_status());
        $this->assertSame([], $this->requests, 'The Akismet plugin has no key.');

        // Akismet's own settings screen saves its key in this option.
        update_option('wordpress_api_key', self::AKISMET_KEY);
        $this->newRequest();

        $refused = $this->create('Synthetic spam');
        $this->assertSame(500, $refused->get_status());
        $this->assertSame(self::BLOCKED, $this->body($refused));
        $this->assertCount(1, $this->requests);
        $this->assertSame('https://rest.akismet.com/1.1/comment-check', $this->requests[0]['url']);
    }

    public function test_comment_defaults_reach_the_pipeline_and_the_posts_configuration(): void
    {
        $this->saveSettings(static function (array $client): array {
            $client['postConfig']['interaction'] = [
                'allow_comments' => true,
                'allow_likes' => false,
                'allow_shares' => false,
                'allow_replies' => false,
                'allow_bookmarks' => false,
                'allow_quotes' => false,
            ];
            $client['postConfig']['limits'] = ['comment_text' => 60, 'reply_text' => 70];
            $client['postConfig']['editing'] = [
                'allow_edits' => false,
                'allow_delete' => false,
                'edit_time_limit' => 30,
            ];
            $client['postConfig']['moderation']['banned_words'] = ['forbiddenword'];

            return $client;
        });

        $config = $this->postsConfig()[$this->post->entity];
        $this->assertSame(
            [
                'allow_comments' => true,
                'allow_likes' => false,
                'allow_shares' => false,
                'allow_replies' => false,
                'allow_view_comments' => true,
                'allow_bookmarks' => false,
                'allow_quotes' => false,
            ],
            $config['interaction']
        );
        $this->assertSame(['comment_text' => 60, 'reply_text' => 70], $config['limits']);
        $this->assertSame(
            ['allow_edits' => false, 'edit_time_limit' => 30, 'allow_delete' => false],
            $config['editing']
        );
        $this->assertSame(
            ['message' => 'Text must not exceed 60 characters.'],
            $this->body($this->create(str_repeat('a', 61)))
        );
        $this->assertSame(self::BLOCKED, $this->body($this->create('A forbiddenword here')));
        $this->assertSame(
            ['message' => 'Replies are not allowed for this post.'],
            $this->body($this->reply('A reply'))
        );
        $like = $this->dispatch(
            'PUT',
            '/posts/' . $this->post->entity . '/like',
            ['Authorization' => 'Bearer ' . $this->user1['token']]
        );
        $this->assertSame('Likes are not allowed.', $this->body($like)['message'] ?? null);
        $this->assertSame(201, $this->create('Short and clean')->get_status());

        $this->saveSettings(static function (array $client): array {
            $client['postConfig']['interaction']['allow_comments'] = false;

            return $client;
        });
        $this->assertSame(
            ['message' => 'Comments are not allowed for this post.'],
            $this->body($this->create('Short and clean'))
        );
    }

    public function test_a_posts_own_settings_reach_the_posts_configuration_and_the_pipeline(): void
    {
        $this->savePost($this->post->entity, static function (array $config): array {
            $config['comment_status'] = 'closed';
            $config['language']['post_language'] = 'fr';
            $config['limits']['comment_text'] = 500;

            return $config;
        });

        $configs = $this->postsConfig();
        $this->assertSame('closed', $configs[$this->post->entity]['comment_status']);
        $this->assertSame('fr', $configs[$this->post->entity]['language']['post_language']);
        $this->assertSame(500, $configs[$this->post->entity]['limits']['comment_text']);
        $this->assertSame('open', $configs[$this->post2->entity]['comment_status'], 'Other posts keep the defaults.');
        $closed = $this->create('On a closed post');
        $this->assertSame(403, $closed->get_status());
        $this->assertSame(['message' => 'Comments are closed for this post.'], $this->body($closed));
        $open = $this->create('On an open post', self::CAPTCHA_TOKEN, $this->post2->entity);
        $this->assertSame(201, $open->get_status());
    }

    public function test_the_widget_placement_reaches_the_widget_configuration(): void
    {
        $this->saveSettings(static function (array $client): array {
            $client['config']['authWidget'] = self::AUTH_WIDGET;
            $client['config']['entityConfig']['selector'] = '.wiring-post';
            $client['config']['entityConfig']['interactionPlacement']['deterministic'] = false;

            return $client;
        });

        $widget = $this->widget();
        $this->assertSame(self::AUTH_WIDGET, $widget['authWidget']);
        $this->assertSame('.wiring-post', $widget['entityConfig']['selector']);
        $this->assertFalse($widget['entityConfig']['interactionPlacement']['deterministic']);
    }

    public function test_the_followers_switch_reaches_the_widget_configuration_and_the_follow_routes(): void
    {
        $follow = fn (): int => $this->dispatch(
            'POST',
            '/profile/' . $this->user2['profile']->author . '/follow',
            ['Authorization' => 'Bearer ' . $this->user1['token']]
        )->get_status();
        $this->assertSame(['enabled' => true, 'suggestions' => false], $this->widget()['followers']);

        $this->saveSettings(static function (array $client): array {
            $client['config']['followers']['enabled'] = false;

            return $client;
        });

        $this->assertSame(['enabled' => false, 'suggestions' => false], $this->widget()['followers']);
        $this->assertSame(403, $follow());
        $this->newRequest();
        $this->saveSettings(static function (array $client): array {
            $client['config']['followers']['enabled'] = true;

            return $client;
        });
        $this->assertSame(200, $follow());
        $this->newRequest();
        $refused = $this->asAdmin('PUT', '/client/update-cid', array_replace_recursive(
            $this->client(),
            ['config' => ['followers' => ['enabled' => 'no']]]
        ));
        $this->assertSame(400, $refused->get_status());
    }

    public function test_the_rich_content_settings_reach_the_widget_configuration(): void
    {
        $this->assertTrue($this->widget()['richContent']['embeds']['youtube'], 'On by default (D133).');

        $this->saveSettings(static function (array $client): array {
            $client['config']['richContent']['embeds']['youtube'] = false;
            $client['config']['richContent']['codeHighlighting'] = false;

            return $client;
        });

        $widget = $this->widget()['richContent'];
        $this->assertFalse($widget['embeds']['youtube']);
        $this->assertTrue($widget['embeds']['vimeo']);
        $this->assertFalse($widget['codeHighlighting']);
        $this->assertSame($widget, $this->client()['config']['richContent'], 'S1 shows what the widget gets.');
        $refused = $this->asAdmin('PUT', '/client/update-cid', array_replace_recursive(
            $this->client(),
            ['config' => ['richContent' => ['embeds' => ['tiktok' => 'yes']]]]
        ));
        $this->assertSame(400, $refused->get_status());
    }

    public function test_the_thread_display_reaches_the_widget_configuration(): void
    {
        $this->assertArrayNotHasKey('thread', $this->widget(), 'The drawer by default (D146).');
        $this->assertSame(['display' => 'drawer', 'inlineMaxHeight' => 640], $this->client()['config']['thread']);

        $this->saveSettings(static function (array $client): array {
            $client['config']['thread']['display'] = 'inline_desktop';
            $client['config']['thread']['inlineMaxHeight'] = 720;

            return $client;
        });

        $this->assertSame(['inlineDesktop' => true, 'inlineMaxHeight' => 720], $this->widget()['thread']);
        $saved = ['display' => 'inline_desktop', 'inlineMaxHeight' => 720];
        $this->assertSame($saved, $this->client()['config']['thread']);
        foreach ([['display' => 'sidebar'], ['inlineMaxHeight' => 300], ['inlineMaxHeight' => 1300]] as $wrong) {
            $refused = $this->asAdmin('PUT', '/client/update-cid', array_replace_recursive(
                $this->client(),
                ['config' => ['thread' => $wrong]]
            ));
            $this->assertSame(400, $refused->get_status());
            $this->assertSame($saved, $this->client()['config']['thread'], 'Nothing saved.');
        }
    }

    public function test_social_accounts_reach_the_widget_configuration_the_save_route_and_the_profile_reads(): void
    {
        $save = fn (): int => $this->dispatch(
            'PUT',
            '/profile/social-links',
            ['Authorization' => 'Bearer ' . $this->user1['token']],
            ['accounts' => ['x' => 'qlwiringx']]
        )->get_status();
        $this->assertArrayNotHasKey('socialLinks', $this->widget()['profile'], 'Off by default (D145).');
        $this->assertSame(403, $save());
        $this->newRequest();

        $this->saveSettings(static function (array $client): array {
            $client['config']['profiles']['socialLinks']['enabled'] = true;
            $client['config']['profiles']['socialLinks']['networks']['x'] = true;

            return $client;
        });

        $this->assertTrue($this->widget()['profile']['socialLinks']);
        $this->assertSame(200, $save());
        $this->newRequest();
        $seen = $this->dispatch(
            'GET',
            '/profile/' . $this->user1['profile']->author . '/get',
            ['Authorization' => 'Bearer ' . $this->user2['token']]
        );
        $this->assertSame(['x'], array_column($this->body($seen)['profile']['socialLinks'], 'network'));
        $this->newRequest();
        $refused = $this->asAdmin('PUT', '/client/update-cid', array_replace_recursive(
            $this->client(),
            ['config' => ['profiles' => ['socialLinks' => ['eligibility' => 'followers']]]]
        ));
        $this->assertSame(400, $refused->get_status());
    }

    public function test_the_wiring_table_lists_every_setting_the_admin_api_returns(): void
    {
        $client = $this->client();
        $paths = [];
        foreach ($client as $key => $value) {
            if ('config' !== $key && 'postConfig' !== $key) {
                $paths[] = (string) $key;
            }
        }
        $paths = array_merge(
            $paths,
            self::leaves($client['config'], 'config'),
            self::leaves($client['postConfig'], 'postConfig'),
            // A post's own `config` holds any path of the full tree (P3), as may the comment defaults.
            self::leaves(PostConfig::DEFAULTS, 'postConfig')
        );
        $listed = self::listedSettings((string) file_get_contents(dirname(__DIR__, 3) . '/docs/settings-wiring.md'));

        $missing = array_values(array_filter(
            array_unique($paths),
            static fn (string $path): bool => !self::isListed($path, $listed)
        ));

        $this->assertNotEmpty($listed);
        $this->assertSame([], $missing, 'docs/settings-wiring.md must list every setting the admin API returns.');
    }

    /**
     * Saves the site's settings as the settings screens do: S1's client, changed, sent back to S2.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $change
     */
    private function saveSettings(callable $change): void
    {
        $client = $change($this->client());
        $response = $this->asAdmin('PUT', '/client/update-cid', $client);
        $this->assertSame(200, $response->get_status(), (string) wp_json_encode($response->get_data()));
        $this->newRequest();
    }

    /**
     * Saves a post's settings as the post form does: P2's configuration, changed, sent to P3.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $change
     */
    private function savePost(string $entity, callable $change): void
    {
        $loaded = $this->asAdmin('GET', '/client/post/local/' . $entity . '/');
        $this->assertSame(200, $loaded->get_status());
        $config = $change($this->body($loaded)['data']['config']);
        $saved = $this->asAdmin(
            'PUT',
            '/client/upsert-post',
            ['cid' => 'local', 'entity' => $entity, 'config' => $config]
        );
        $this->assertSame(200, $saved->get_status(), (string) wp_json_encode($saved->get_data()));
        $this->newRequest();
    }

    /**
     * The site's client as S1 returns it.
     *
     * @return array<string, mixed>
     */
    private function client(): array
    {
        $response = $this->asAdmin('GET', '/user/clients');
        $this->assertSame(200, $response->get_status());

        return $this->body($response)['clients'][0];
    }

    /**
     * Calls the admin API as the administrator, with the REST nonce, then signs out: the public API is called with
     * the members' tokens.
     *
     * @param array<string, mixed>|null $body
     */
    private function asAdmin(string $method, string $path, ?array $body = null): WP_REST_Response
    {
        wp_set_current_user($this->admin);
        $request = new WP_REST_Request($method, '/quelora/v1/admin' . $path);
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        if (null !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }
        $response = rest_do_request($request);
        wp_set_current_user(0);

        return $response;
    }

    /**
     * The `GET /config` body.
     *
     * @return array<string, mixed>
     */
    private function widget(): array
    {
        $response = $this->dispatch('GET', '/config');
        $this->assertSame(200, $response->get_status());

        return $this->body($response);
    }

    /**
     * The `config` of each scenario post in `GET /posts/stats`, by entity.
     *
     * @return array<string, array<string, mixed>>
     */
    private function postsConfig(): array
    {
        $entities = (string) wp_json_encode([$this->post->entity, $this->post2->entity]);
        $response = $this->dispatch('GET', '/posts/stats?entities=' . rawurlencode($entities));
        $this->assertSame(200, $response->get_status());
        $configs = [];
        foreach ($this->body($response)['posts'] as $item) {
            $configs[$item['entity']] = $item['config'];
        }

        return $configs;
    }

    /**
     * Creates a comment as user 1, with a captcha token unless it is null.
     */
    private function create(
        string $text,
        ?string $token = self::CAPTCHA_TOKEN,
        ?string $entity = null
    ): WP_REST_Response {
        return $this->dispatch(
            'POST',
            '/comments/' . ($entity ?? $this->post->entity) . '/comment',
            ['Authorization' => 'Bearer ' . $this->user1['token'], 'X-Captcha-Token' => $token],
            ['text' => $text]
        );
    }

    /**
     * Replies as user 1 to the scenario's comment.
     */
    private function reply(string $text): WP_REST_Response
    {
        return $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars['COMMENT_ID'] . '/reply',
            ['Authorization' => 'Bearer ' . $this->user1['token'], 'X-Captcha-Token' => self::CAPTCHA_TOKEN],
            ['text' => $text]
        );
    }

    /**
     * Asks for the translation of the scenario's comment as user 1.
     */
    private function translate(): WP_REST_Response
    {
        return $this->dispatch(
            'GET',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars['COMMENT_ID'] . '/translate',
            ['Authorization' => 'Bearer ' . $this->user1['token']]
        );
    }

    /**
     * Answers a host's requests with a recorded answer of tests/fixtures/.
     */
    private function answer(string $host, string $fixture, int $status = 200): void
    {
        $this->answerRaw($host, (string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/' . $fixture), $status);
    }

    /**
     * Answers a host's requests with a body.
     */
    private function answerRaw(string $host, string $body, int $status = 200): void
    {
        $this->answers[$host] = [$status, $body];
    }

    private function store(): SiteSettingsStore
    {
        return new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource()));
    }

    /**
     * The dotted paths of a tree's leaves: values that are not objects with keys (lists and empty objects included).
     *
     * @param mixed $tree
     * @return list<string>
     */
    private static function leaves(mixed $tree, string $prefix): array
    {
        if (!is_array($tree) || [] === $tree || array_keys($tree) === range(0, count($tree) - 1)) {
            return [$prefix];
        }
        $paths = [];
        foreach ($tree as $key => $value) {
            $paths = array_merge($paths, self::leaves($value, $prefix . '.' . $key));
        }

        return $paths;
    }

    /**
     * The paths the document's tables list: the code spans of each row's first cell.
     *
     * @return list<string>
     */
    private static function listedSettings(string $markdown): array
    {
        $listed = [];
        foreach (explode("\n", $markdown) as $line) {
            if (!str_starts_with($line, '| `')) {
                continue;
            }
            $cells = explode('|', $line);
            preg_match_all('/`([^`]+)`/', $cells[1] ?? '', $spans);
            foreach ($spans[1] as $span) {
                $listed[] = $span;
            }
        }

        return $listed;
    }

    /**
     * Whether a path is listed itself or under a `prefix.*` entry.
     *
     * @param list<string> $listed
     */
    private static function isListed(string $path, array $listed): bool
    {
        foreach ($listed as $entry) {
            if ($entry === $path) {
                return true;
            }
            if (str_ends_with($entry, '.*') && str_starts_with($path, substr($entry, 0, -1))) {
                return true;
            }
        }

        return false;
    }
}
