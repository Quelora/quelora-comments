<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud;

use Quelora\Comments\Api\Public\WidgetConfig;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\CloudServices;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Sync\CloudProfileSync;
use Quelora\Comments\Cloud\Sync\CloudProfileUpsertJob;
use Quelora\Comments\Domain\Identity\HmacJwt;
use Quelora\Comments\Domain\Identity\InvalidToken;
use Quelora\Comments\Domain\Identity\TokenMintEndpoint;
use Quelora\Comments\Domain\Identity\WordPressAuthUrls;
use Quelora\Comments\Frontend\PageConfig;
use Quelora\Comments\Frontend\WidgetAssets;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Id\AuthorId;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Integration\Api\Admin\Cloud\CloudModeTestCase;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;
use Quelora\Comments\Tests\Unit\Doubles\MockCloudAdmin;
use WPDieException;

/**
 * The widget in cloud mode (stage 5.3, specs/cloud-mode.md §5): the page points the widget at the cloud public API
 * with the site's `cid` and no local configuration, the same page for every visitor; tokens are signed with the cloud
 * widget secret and carry the local claims; the first token queues the user's profile sync; connecting and switching
 * set the cloud client's login and CORS values and change `configVersion`. The loaded plugin against the mock cloud.
 */
final class WidgetCloudModeTest extends CloudModeTestCase
{
    private const VERSION = '9.9.9-test';

    public function test_connecting_set_the_cloud_clients_login_and_cors_values(): void
    {
        $config = $this->cloud->admin->config;

        $this->assertFalse($config['login']['queloraSession']);
        $this->assertSame(wp_login_url(), $config['login']['loginUrl']);
        $this->assertSame((new WordPressAuthUrls())->logout(), $config['login']['logoutUrl']);
        $this->assertSame(MockCloudAdmin::JWT_SECRET, $config['login']['jwtSecret'], 'The widget secret is kept.');
        $this->assertTrue($config['cors']['enabled']);
        $this->assertContains(self::siteOrigin(), $config['cors']['allowedOrigins']);
    }

    public function test_the_page_points_the_widget_at_the_cloud(): void
    {
        $config = $this->pageConfig()->widget();

        $this->assertSame(MockCloud::PUBLIC_API, $config['apiUrl']);
        $this->assertSame((new ClientId(new WordPressOptionStore()))->current(), $config['cid'], 'One identity (D99).');
        $this->assertArrayNotHasKey('bootstrapConfig', $config, 'The widget fetches the cloud\'s /config.');
        $this->assertSame(['enabled' => true], $config['serviceWorker'], 'Push waits for the cloud\'s VAPID key.');
        $this->assertMatchesRegularExpression('/^9\.9\.9-test-cloud-[0-9a-f]{8}$/', $config['configVersion']);
        $this->assertSame(
            ['shareUsesHref' => true, 'interactionPlacement' => ['deterministic' => true]],
            $config['overrides']['entityConfig']
        );
        $login = $config['overrides']['login'];
        $this->assertFalse($login['queloraSession']);
        $this->assertSame([], $login['providers']);
        $this->assertSame(wp_login_url(), $login['loginUrl']);
        $this->assertSame(admin_url('profile.php'), $login['profileUrl']);
        $this->assertSame(
            ['allowPasswordChange' => false, 'rememberSession' => false],
            $config['overrides']['profile'],
        );
        $store = ['name' => 'ActivitiesWorkerDB', 'path' => './modules/notifications/activitiesWorker.db.js'];
        $this->assertSame(['worker' => [$store]], array_diff_key($config['overrides']['plugins'], ['ui' => 1]));
        $ui = $config['overrides']['plugins']['ui'];
        $this->assertCount(1, $ui, 'The modules of the vendored build, not the cloud\'s list.');
        $this->assertSame('Live', $ui[0]['name'], 'The live mode chunk (D159): the cloud runs the live WebSocket.');
        $this->assertMatchesRegularExpression(
            '#/quelora-comments/widget/extensions/live\.js\?ver=[^&]+$#',
            $ui[0]['path']
        );
        $this->assertStringEndsWith('/quelora-comments/widget/', $config['assetPath'], 'The vendored build.');
        $this->assertSame([], $this->cloud->requests, 'A page view calls nothing.');
    }

    /**
     * specs/gamification.md §10.1: with the gamification module reported by the cloud, the page lists the build's
     * chunk (the cloud's own manifest points at a file the community build lacks) and takes the members' frames from
     * the cloud public API's origin; without it, neither.
     */
    public function test_the_cloud_gamification_module_loads_the_builds_chunk(): void
    {
        $before = $this->pageConfig()->widget();
        $this->assertSame(['Live'], array_column($before['overrides']['plugins']['ui'], 'name'));
        $this->assertStringEndsWith('/quelora-comments/widget', $before['assetBaseUrl']);

        (new CloudStatus(new WordPressOptionStore()))->recordIntegration(
            ['enterpriseModules' => ['liveMode', 'gamification']],
            '1'
        );
        $config = $this->pageConfig()->widget();

        $ui = $config['overrides']['plugins']['ui'];
        $this->assertSame(['Live', 'Gamification', 'SSEService'], array_column($ui, 'name'));
        $this->assertMatchesRegularExpression(
            '#/quelora-comments/widget/extensions/gamification\.js\?ver=[^&]+$#',
            $ui[1]['path']
        );
        $this->assertSame(MockCloud::PUBLIC_API, $config['assetBaseUrl'], 'The origin of the cloud public API.');
        $this->assertStringEndsWith('/quelora-comments/widget/', $config['assetPath'], 'The build stays local.');
        $this->assertArrayNotHasKey('rtcServers', $config, 'No P2P hosts: the widget has no P2P layer.');
        $this->assertSame([], $this->cloud->requests, 'A page view calls nothing.');
    }

    /**
     * Post surveys are a cloud feature: with the surveys module reported by the cloud, the page lists the build's
     * survey chunk; without it, not.
     */
    public function test_the_cloud_surveys_module_loads_the_builds_survey_chunk(): void
    {
        $status = new CloudStatus(new WordPressOptionStore());
        $status->recordIntegration(['enterpriseModules' => ['gamification']], '1');
        $before = $this->pageConfig()->widget()['overrides']['plugins']['ui'];
        $this->assertSame(['Live', 'Gamification'], array_column($before, 'name'));

        $status->recordIntegration(['enterpriseModules' => ['surveys', 'gamification']], '1');
        $ui = $this->pageConfig()->widget()['overrides']['plugins']['ui'];

        $this->assertSame(['Live', 'Gamification', 'Survey'], array_column($ui, 'name'));
        $this->assertMatchesRegularExpression(
            '#/quelora-comments/widget/extensions/survey\.js\?ver=[^&]+$#',
            $ui[2]['path']
        );
        $this->assertSame([], $this->cloud->requests, 'A page view calls nothing.');
    }

    /**
     * A site's sponsored comments are a cloud feature: with the advertising module reported by the cloud, the page
     * lists the build's spotlight chunk; without it, not.
     */
    public function test_the_cloud_advertising_module_loads_the_builds_spotlight_chunk(): void
    {
        $status = new CloudStatus(new WordPressOptionStore());
        $status->recordIntegration(['enterpriseModules' => ['surveys']], '1');
        $before = $this->pageConfig()->widget()['overrides']['plugins']['ui'];
        $this->assertSame(['Live', 'Survey'], array_column($before, 'name'));

        $status->recordIntegration(['enterpriseModules' => ['advertising', 'surveys']], '1');
        $ui = $this->pageConfig()->widget()['overrides']['plugins']['ui'];

        $this->assertSame(['Live', 'Survey', 'Spotlight'], array_column($ui, 'name'));
        $this->assertMatchesRegularExpression(
            '#/quelora-comments/widget/extensions/spotlight\.js\?ver=[^&]+$#',
            $ui[2]['path']
        );
        $this->assertSame([], $this->cloud->requests, 'A page view calls nothing.');
    }

    /**
     * The real-time notification stream is listed, with its worker side, only when the cloud reported a module that
     * streams notifications; without one the widget polls.
     */
    public function test_a_streaming_cloud_module_loads_the_builds_sse_chunks(): void
    {
        $status = new CloudStatus(new WordPressOptionStore());
        $status->recordIntegration(['enterpriseModules' => ['surveys']], '1');
        $before = $this->pageConfig()->widget()['overrides']['plugins'];
        $this->assertNotContains('SSEService', array_column($before['ui'], 'name'));
        $this->assertNotContains('SSEWorker', array_column($before['worker'], 'name'));

        foreach (['liveMode', 'network'] as $module) {
            $status->recordIntegration(['enterpriseModules' => [$module]], '1');
            $plugins = $this->pageConfig()->widget()['overrides']['plugins'];

            $this->assertSame(['Live', 'SSEService'], array_column($plugins['ui'], 'name'), $module);
            $this->assertMatchesRegularExpression(
                '#/quelora-comments/widget/extensions/sse\.js\?ver=[^&]+$#',
                $plugins['ui'][1]['path']
            );
            $this->assertContains(
                ['name' => 'SSEWorker', 'path' => './modules/sse/sseWorker.js'],
                $plugins['worker'],
                $module
            );
        }
        $this->assertSame([], $this->cloud->requests, 'A page view calls nothing.');
    }

    /**
     * D128: whatever the cloud client has on, the visitors' browsers contact no other service than in local mode.
     */
    public function test_the_page_turns_off_what_the_local_body_turns_off(): void
    {
        $overrides = $this->pageConfig()->widget()['overrides'];

        $this->assertSame(['enabled' => false, 'provider' => 'none', 'apiKey' => ''], $overrides['geolocation']);
        $this->assertSame(
            ['enable_mic_transcription' => false, 'save_comment_audio' => false, 'show_mic_button' => false],
            $overrides['audio']
        );
        $this->assertSame(
            [
                'Google' => ['clientId' => ''],
                'Facebook' => ['appId' => ''],
                'Apple' => ['clientId' => ''],
                'X' => ['clientId' => ''],
            ],
            $overrides['login']['providerDetails'],
            'Blank ids, which the widget\'s deep merge cannot keep from the cloud.'
        );
        $body = $this->widgetConfig()->body();
        $this->assertSame($body['geolocation'], $overrides['geolocation'], 'The local body\'s values.');
        // The local body sends the site's audio settings (stage 11.3); off by default, they draw what the override
        // draws.
        $this->assertEquals(
            array_intersect_key($body['audio'], $overrides['audio']),
            $overrides['audio'],
            'The local body\'s values.'
        );
    }

    public function test_every_visitor_gets_the_same_page_without_a_secret(): void
    {
        $postId = self::factory()->post->create(['post_status' => 'publish', 'comment_status' => 'open']);
        wp_set_current_user(0);
        $anonymous = $this->pageConfig()->script();
        $userId = self::factory()->user->create(['role' => 'subscriber', 'user_email' => 'dana@example.test']);
        wp_set_current_user($userId);
        $member = $this->pageConfig()->script();
        $page = $this->postPage($postId);

        $this->assertSame($anonymous, $member, 'A page cache may serve one visitor\'s page to another.');
        $this->assertStringContainsString('window.QUELORA_CONFIG', $page);
        $this->assertStringContainsString('cloud-api.example.test', $page, 'The loaded plugin prints cloud mode.');
        $this->assertDoesNotMatchRegularExpression('/eyJ[\w-]+\.[\w-]+\.[\w-]+/', $page, 'No token.');
        $this->assertStringNotContainsString('dana', $page);
        $this->assertStringNotContainsString(AuthorId::fromUserId($userId), $page);
        foreach (MockCloudAdmin::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $page . $member);
        }
        $this->assertSame([], $this->cloud->requests);
    }

    public function test_switching_modes_changes_the_config_version(): void
    {
        $inCloud = $this->pageConfig()->widget();

        $this->services()->modeSwitch()->toLocal();
        $local = $this->pageConfig()->widget();
        $this->assertSame([], $this->cloud->requests, 'Back to local calls nothing.');
        $this->services()->modeSwitch()->toCloud();
        $again = $this->pageConfig()->widget();

        $this->assertSame(untrailingslashit(rest_url('quelora/v1')), $local['apiUrl']);
        $this->assertArrayHasKey('bootstrapConfig', $local, 'Local mode prints its own configuration again.');
        $this->assertSame(['entityConfig' => ['shareUsesHref' => true]], $local['overrides']);
        $this->assertSame(MockCloud::PUBLIC_API, $again['apiUrl']);
        $this->assertNotSame($inCloud['configVersion'], $again['configVersion'], 'A cached config is dropped.');
        $this->assertSame(['GET /user/clients', 'PUT /client/update-cid'], $this->cloudCalls());
        $this->assertSame(CloudMode::CLOUD, (new CloudMode(new WordPressOptionStore()))->current());
    }

    /**
     * D146: the thread in the page is the site's own display preference. In cloud mode the settings screen saves it
     * in the local settings, never in the cloud, and the page sends it as an override while it is on.
     */
    public function test_the_thread_in_the_page_is_a_local_setting_sent_as_an_override(): void
    {
        $this->assertArrayNotHasKey('thread', $this->pageConfig()->widget()['overrides'], 'Off by default.');
        $this->assertArrayNotHasKey('goTo', $this->pageConfig()->widget()['overrides']['entityConfig']);
        $this->logIn('administrator');
        $client = $this->body($this->call('GET', '/user/clients', null, ['cid' => 'local']))['clients'][0];
        $this->assertSame(['display' => 'drawer', 'inlineMaxHeight' => 640], $client['config']['thread']);

        $client['config']['thread'] = ['display' => 'inline_desktop', 'inlineMaxHeight' => 480];
        $saved = $this->call('PUT', '/client/update-cid', [
            'cid' => 'local',
            'description' => 'Cloud site',
            'config' => $client['config'],
            'postConfig' => $client['postConfig'],
        ]);

        $this->assertSame(200, $saved->get_status());
        $inline = ['display' => 'inline_desktop', 'inlineMaxHeight' => 480];
        $this->assertSame($inline, $this->body($saved)['client']['config']['thread']);
        $this->assertSame(
            ['inlineDesktop' => true, 'inlineMaxHeight' => 480],
            $this->pageConfig()->widget()['overrides']['thread']
        );
        // A listing's comment button leads to the post while the thread is in the page.
        $this->assertTrue($this->pageConfig()->widget()['overrides']['entityConfig']['goTo']);
        $this->assertArrayNotHasKey('thread', $this->cloud->admin->config, 'The cloud never gets the module.');
        $again = $this->body($this->call('GET', '/user/clients', null, ['cid' => 'local']))['clients'][0];
        $this->assertSame($inline, $again['config']['thread']);

        $again['config']['thread'] = ['display' => 'drawer', 'inlineMaxHeight' => 480];
        $this->call('PUT', '/client/update-cid', [
            'cid' => 'local',
            'description' => 'Cloud site',
            'config' => $again['config'],
            'postConfig' => $again['postConfig'],
        ]);
        $this->assertArrayNotHasKey('thread', $this->pageConfig()->widget()['overrides'], 'Off: left out.');
        $this->assertArrayNotHasKey('goTo', $this->pageConfig()->widget()['overrides']['entityConfig']);
    }

    public function test_a_cloud_settings_save_changes_the_config_version(): void
    {
        $before = $this->pageConfig()->widget()['configVersion'];
        $this->logIn('administrator');
        $client = $this->body($this->call('GET', '/user/clients', null, ['cid' => 'local']))['clients'][0];

        $saved = $this->call('PUT', '/client/update-cid', [
            'cid' => 'local',
            'description' => 'Cloud site',
            'config' => $client['config'],
            'postConfig' => $client['postConfig'],
        ]);

        $this->assertSame(200, $saved->get_status());
        $this->assertNotSame($before, $this->pageConfig()->widget()['configVersion']);
    }

    public function test_tokens_are_signed_with_the_cloud_widget_secret_and_carry_the_local_claims(): void
    {
        $userId = self::factory()->user->create([
            'role' => 'subscriber',
            'user_email' => 'erin@example.test',
            'first_name' => 'Erin',
            'last_name' => 'Cloud',
        ]);

        $claims = HmacJwt::decode($this->mint($userId), Secret::of(MockCloud::WIDGET_SECRET));

        $this->assertSame(AuthorId::fromUserId($userId), $claims['author']);
        $this->assertSame($claims['author'], $claims['sub']);
        $this->assertSame($userId, $claims['uid']);
        $this->assertSame('Erin', $claims['given_name']);
        $this->assertSame(MockCloud::PUBLIC_API, $claims['iss']);
        $this->assertSame(MockCloud::PUBLIC_API, $claims['aud']);
        $this->assertArrayNotHasKey('email', $claims, 'Minimal claims (D97).');
        $this->assertSame([], $this->cloud->requests, 'Minting calls nothing.');
    }

    public function test_the_first_token_queues_one_profile_sync(): void
    {
        $userId = self::factory()->user->create([
            'role' => 'subscriber',
            'user_email' => 'finn@example.test',
            'first_name' => 'Finn',
        ]);
        $author = AuthorId::fromUserId($userId);

        $this->mint($userId);
        $this->mint($userId);
        $this->assertSame(1, self::queued(), 'The renewals of one visit queue one sync.');
        $this->assertSame([], $this->cloud->requests);

        do_action(JobScheduler::RUN_HOOK);

        $this->assertSame(
            [
                'author' => $author,
                'given_name' => 'Finn',
                'family_name' => '',
                'email' => 'finn@example.test',
                'picture' => get_avatar_url($userId),
                'locale' => get_user_locale($userId),
            ],
            $this->cloud->profiles[$author] ?? null,
            'The cloud learns the e-mail address from the sync.'
        );
        $this->assertArrayHasKey('syncedAt', CloudProfileSync::state($userId)[$this->siteCid] ?? []);
        $this->assertSame(0, self::queued(), 'The job ran.');
        $this->mint($userId);
        $this->assertSame(0, self::queued(), 'A synced user is not queued again.');
    }

    /**
     * A page of another site can make a member's browser send the request, but not with the member's nonce
     * (WordPress.org review of 2026-12-29).
     */
    public function test_a_forged_request_gets_no_token_and_queues_no_profile_sync(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $this->assertSame(['success' => false], $this->ajax([]));
        $this->assertSame(['success' => false], $this->ajax(['nonce' => 'forged']));
        $this->assertSame(0, self::queued());

        $this->assertTrue($this->ajax(['nonce' => wp_create_nonce('wp_rest')])['success']);
        $this->assertSame(1, self::queued(), 'The member\'s own page does.');
        unset($_SERVER['REQUEST_METHOD']);
    }

    public function test_in_local_mode_tokens_use_the_local_secret_and_queue_nothing(): void
    {
        update_option(OptionNames::MODE, CloudMode::LOCAL);
        $userId = self::factory()->user->create(['role' => 'subscriber']);

        $token = $this->mint($userId);

        $this->assertSame(0, self::queued());
        $this->assertSame([], $this->cloud->requests);
        try {
            HmacJwt::decode($token, Secret::of(MockCloud::WIDGET_SECRET));
            $this->fail('A local token is not signed with the cloud widget secret.');
        } catch (InvalidToken) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * The page configuration as the plugin builds it.
     */
    private function pageConfig(): PageConfig
    {
        return new PageConfig(
            new ClientId(new WordPressOptionStore()),
            $this->widgetConfig(),
            new WidgetAssets(QUELORA_COMMENTS_FILE, self::VERSION),
            $this->services()->widget(self::VERSION)
        );
    }

    /**
     * The local `/config` body's builder.
     */
    private function widgetConfig(): WidgetConfig
    {
        $options = new WordPressOptionStore();

        return new WidgetConfig(
            new SiteSettingsStore($options, new SecretCipher(new WordPressKeySource())),
            new SitePostConfigStore($options),
            new WordPressAuthUrls(),
            self::VERSION
        );
    }

    /**
     * The cloud objects as the plugin builds them, over the mock cloud.
     */
    private function services(): CloudServices
    {
        $options = new WordPressOptionStore();

        return Plugin::cloudServices($options, new SecretCipher(new WordPressKeySource()), new ClientId($options));
    }

    /**
     * A token from the loaded plugin's mint endpoint, for the user.
     */
    private function mint(int $userId): string
    {
        wp_set_current_user($userId);
        $response = self::endpoint()->respond('POST');
        $this->assertSame(200, $response->status);
        $data = $response->body['data'];
        $this->assertIsArray($data);
        $this->assertIsString($data['token']);

        return $data['token'];
    }

    /**
     * The JSON answer of the loaded plugin's mint endpoint to an admin-ajax request with these fields.
     *
     * @param array<string, string> $fields
     *
     * @return array<string, mixed>
     */
    private function ajax(array $fields): array
    {
        $die = static fn (): callable => static function (): void {
            throw new WPDieException();
        };
        add_filter('wp_doing_ajax', '__return_true');
        add_filter('wp_die_ajax_handler', $die, 99);
        $_REQUEST = $fields;
        ob_start();
        try {
            self::endpoint()->handle();
            $this->fail('The endpoint ends the request.');
        } catch (WPDieException) {
            $answer = json_decode((string) ob_get_contents(), true);
        } finally {
            ob_end_clean();
            $_REQUEST = [];
            remove_filter('wp_die_ajax_handler', $die, 99);
            remove_filter('wp_doing_ajax', '__return_true');
        }
        $this->assertIsArray($answer);

        return $answer;
    }

    /**
     * The mint endpoint the loaded plugin hooked on admin-ajax.
     */
    private static function endpoint(): TokenMintEndpoint
    {
        global $wp_filter;
        foreach ($wp_filter['wp_ajax_' . TokenMintEndpoint::ACTION]->callbacks ?? [] as $callbacks) {
            foreach ($callbacks as $callback) {
                $function = $callback['function'];
                if (is_array($function) && $function[0] instanceof TokenMintEndpoint) {
                    return $function[0];
                }
            }
        }
        self::fail('The plugin hooks its mint endpoint.');
    }

    /**
     * The profile syncs waiting in the queue.
     */
    private static function queued(): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a test's count of the plugin's own queue.
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE type = %s AND status = %s',
            $wpdb->prefix . 'quelora_jobs',
            CloudProfileUpsertJob::TYPE,
            'pending'
        ));
    }

    /**
     * A published post's page as the current visitor gets it from the loaded plugin.
     */
    private function postPage(int $postId): string
    {
        $this->go_to((string) get_permalink($postId));
        // A new script queue, as a page request has: the loader and its configuration print in the footer.
        $GLOBALS['wp_scripts'] = null;
        ob_start();
        do_action('wp_head');
        while (have_posts()) {
            the_post();
            the_content();
        }
        do_action('wp_footer');

        return (string) ob_get_clean();
    }
}
