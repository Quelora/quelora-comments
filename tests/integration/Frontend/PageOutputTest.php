<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Frontend;

use Quelora\Comments\Domain\Identity\TokenMintEndpoint;
use Quelora\Comments\Domain\Profiles\InterfaceLanguage;
use Quelora\Comments\Frontend\AnchorPlacement;
use Quelora\Comments\Frontend\PageConfig;
use Quelora\Comments\Frontend\WidgetAssets;
use Quelora\Comments\Frontend\WidgetLoader;

/**
 * The page a page cache may store (decision D3): what the plugin adds is the same for every visitor and holds no
 * credential, so a page rendered for one user and served to another hands over nothing. Each visitor's token comes
 * from the mint endpoint, for the cookies that visitor sends (TokenMintAjaxTest).
 */
final class PageOutputTest extends FrontendTestCase
{
    public function test_every_visitor_receives_the_same_page(): void
    {
        $postId = $this->publishedPost();
        $alice = self::factory()->user->create(['role' => 'subscriber', 'user_login' => 'alice-fixture']);
        $bob = self::factory()->user->create(['role' => 'editor', 'user_login' => 'bob-fixture']);

        wp_set_current_user(0);
        $anonymous = $this->render($postId);
        wp_set_current_user($alice);
        $forAlice = $this->render($postId);
        wp_set_current_user($bob);
        $forBob = $this->render($postId);

        $this->assertStringContainsString('window.QUELORA_CONFIG', $anonymous);
        $this->assertSame($anonymous, $forAlice);
        $this->assertSame($anonymous, $forBob);
    }

    public function test_the_page_holds_no_token_nonce_or_user_data(): void
    {
        $postId = $this->publishedPost();
        $userId = self::factory()->user->create([
            'role' => 'subscriber',
            'user_login' => 'carol-fixture',
            'user_email' => 'carol@example.test',
        ]);
        wp_set_current_user($userId);

        $html = $this->render($postId);

        $this->assertDoesNotMatchRegularExpression('/eyJ[\w-]+\.[\w-]+\.[\w-]+/', $html, 'No JWT.');
        foreach ([TokenMintEndpoint::ACTION, 'wp_rest', -1, 'log-out'] as $action) {
            $this->assertStringNotContainsString(wp_create_nonce($action), $html, "No nonce for {$action}.");
        }
        $this->assertStringNotContainsString('carol', $html);
        $this->assertStringNotContainsString(hash('sha256', (string) $userId), $html);
        $this->assertStringNotContainsString('_wpnonce', $html);
    }

    public function test_the_page_holds_the_anchor_config_and_loader(): void
    {
        $postId = $this->publishedPost();

        $html = $this->render($postId);

        $this->assertStringContainsString(
            AnchorPlacement::markup($postId, (string) get_permalink($postId)),
            $html
        );
        $this->assertSame(1, substr_count($html, 'data-entity-anchor='));
        // WordPress 6.6 wraps inline scripts in a CDATA comment when the theme does not declare HTML5 scripts.
        $this->assertMatchesRegularExpression(
            '~<script[^>]* id="quelora-comments-loader-js-before">\s*(?:/\* <!\[CDATA\[ \*/\s*)?'
            . 'window\.QUELORA_CONFIG = .*'
            . 'window\.QUELORA_BOOT = .*</script>\s*<script(?=[^>]* id="quelora-comments-loader-js")'
            . '[^>]* src="[^"]*/src/Frontend/loader\.js\?ver=' . preg_quote(self::VERSION, '~') . '"[^>]*></script>~s',
            $html,
            'The configuration, then the loader file, enqueued in the footer.'
        );
        $this->assertStringNotContainsString('type="module"', $html, 'The widget is loaded later, by the loader.');
    }

    public function test_the_loader_is_a_classic_script_file_of_the_plugin(): void
    {
        $file = dirname(QUELORA_COMMENTS_FILE) . '/src/Frontend/loader.js';

        $this->assertFileExists($file);
        $source = (string) file_get_contents($file);
        $this->assertStringContainsString("'quelora:token-invalid'", $source);
        $this->assertStringNotContainsString('import ', $source, 'Not a module.');
        $this->assertStringNotContainsString('export ', $source, 'Not a module.');
    }

    public function test_a_page_without_quelora_gets_nothing(): void
    {
        $postId = $this->publishedPost(['comment_status' => 'closed']);

        $this->assertSame('<p>Post body.</p>', $this->render($postId));
    }

    public function test_the_widget_config_points_only_at_the_site(): void
    {
        $config = $this->config->widget();

        $this->assertMatchesRegularExpression('/^QU-[A-Z0-9]{8}-[A-Z0-9]{5}$/', $config['cid']);
        $this->assertSame(untrailingslashit(rest_url('quelora/v1')), $config['apiUrl']);
        $this->assertStringEndsWith('/quelora-comments/widget/', $config['assetPath']);
        $version = self::assetVersion();
        $this->assertSame($config['assetPath'] . 'worker/queloraWorker.js?ver=' . $version, $config['workerPath']);
        $this->assertSame($version, $config['buildVersion']);
        $this->assertFalse($config['autoInit']);
        $this->assertSame(['enabled' => false], $config['serviceWorker']);
        $emoji = $config['assetPath'] . 'vendor/emoji-mart/';
        $this->assertSame(
            [
                'enabled' => true,
                'scriptUrl' => $emoji . 'browser.js?ver=' . $version,
                'dataUrl' => $emoji . 'native.json?ver=' . $version,
                'i18nUrl' => $emoji . 'i18n/en.json?ver=' . $version,
            ],
            $config['emoji']
        );
        $this->assertSame(['deleteWithReplies' => true], $config['comments']);
        $this->assertSame(['default' => 'en'], $config['language']);
        $this->assertSame(120000, $config['notifications']['pollNetworkMs']);
        // D89: the remote body adds `newPosts`, which the widget deep-merges beside the poll interval.
        $this->assertSame(['newPosts' => false], $config['bootstrapConfig']['notifications']);
        $this->assertSame(['entityConfig' => ['shareUsesHref' => true]], $config['overrides']);

        $remote = $config['bootstrapConfig'];
        $this->assertFalse($remote['login']['queloraSession']);
        $this->assertSame('', $remote['login']['baseUrl']);
        $this->assertSame([], $remote['login']['providers']);
        $this->assertFalse($remote['captcha']['enabled']);
        $this->assertFalse($remote['geolocation']['enabled']);
        $this->assertFalse($remote['comments']['allowGif']);
        $this->assertNull($remote['vapid']['publicKey']);
        $this->assertSame(admin_url('profile.php'), $remote['login']['profileUrl']);
        $this->assertSame(['enabled' => true, 'suggestions' => false], $remote['followers']);

        $siteHost = wp_parse_url(home_url(), PHP_URL_HOST);
        $json = (string) wp_json_encode($config, JSON_UNESCAPED_SLASHES);
        preg_match_all('#\b(?:https?|wss?)://([^/"?:]+)#', $json, $hosts);
        $this->assertNotEmpty($hosts[1]);
        $this->assertSame([$siteHost], array_values(array_unique($hosts[1])));
    }

    public function test_the_widget_starts_in_the_site_language_when_it_ships_it(): void
    {
        $locale = 'de_DE';
        $filter = static function () use (&$locale): string {
            return $locale;
        };
        add_filter('locale', $filter);
        $german = $this->config->widget()['language'];
        $locale = 'nl_NL';
        $dutch = $this->config->widget()['language'];
        remove_filter('locale', $filter);

        $this->assertSame(['default' => 'de'], $german);
        $this->assertSame(['default' => 'en'], $dutch, 'No Dutch translation: English rather than a 404.');
    }

    public function test_the_emoji_picker_is_served_by_the_site_in_its_language(): void
    {
        $locale = 'pt_BR';
        $filter = static function () use (&$locale): string {
            return $locale;
        };
        add_filter('locale', $filter);
        $portuguese = $this->config->widget()['emoji'];
        $locale = 'he_IL';
        $hebrew = $this->config->widget()['emoji'];
        remove_filter('locale', $filter);

        $this->assertStringContainsString('/vendor/emoji-mart/i18n/pt.json?', $portuguese['i18nUrl']);
        $this->assertStringContainsString('/vendor/emoji-mart/i18n/en.json?', $hebrew['i18nUrl'], 'No Hebrew labels.');
        foreach (['scriptUrl', 'dataUrl', 'i18nUrl'] as $key) {
            $path = (string) wp_parse_url($portuguese[$key], PHP_URL_PATH);
            $file = QUELORA_COMMENTS_DIR . 'widget/' . substr($path, strpos($path, '/widget/') + strlen('/widget/'));
            $this->assertFileExists($file, $key);
        }
    }

    public function test_the_emoji_labels_cover_the_widget_languages_emoji_mart_translates(): void
    {
        $files = glob(QUELORA_COMMENTS_DIR . 'widget/vendor/emoji-mart/i18n/*.json');
        $this->assertNotFalse($files);
        $vendored = array_map(static fn (string $file): string => basename($file, '.json'), $files);
        sort($vendored);

        $this->assertSame($vendored, PageConfig::EMOJI_LANGUAGES);
        $this->assertSame([], array_diff(PageConfig::EMOJI_LANGUAGES, InterfaceLanguage::SHIPPED));
        $this->assertFileExists(QUELORA_COMMENTS_DIR . 'widget/vendor/emoji-mart/LICENSE');
    }

    public function test_the_asset_version_is_the_plugin_version_and_the_vendored_build(): void
    {
        $version = self::assetVersion();
        $this->assertMatchesRegularExpression('/^9\.9\.9-test-[0-9a-f]{7}$/', $version);

        $config = $this->config->widget();
        $this->assertSame($version, $config['buildVersion'], 'A new build never reads translations cached by another.');
        $this->assertSame($version, $this->config->loader()['ver'], 'The script and stylesheet the loader adds.');
        $this->assertStringEndsWith('?ver=' . $version, $config['workerPath']);
        $this->assertStringEndsWith('?ver=' . $version, $config['emoji']['scriptUrl']);
        $this->assertMatchesRegularExpression(
            '/^9\.9\.9-test-[0-9a-f]{8}$/',
            $config['bootstrapConfig']['configVersion'],
            'configVersion follows the plugin version and the body, not the build.'
        );
    }

    public function test_without_build_info_the_asset_version_is_the_plugin_version(): void
    {
        $folder = get_temp_dir() . 'quelora-no-build-' . wp_generate_password(8, false);
        $config = $this->pageConfig(new WidgetAssets($folder . '/quelora-comments.php', self::VERSION))->widget();

        $this->assertSame(self::VERSION, $config['buildVersion']);
        $this->assertStringEndsWith('worker/queloraWorker.js?ver=' . self::VERSION, $config['workerPath']);
        $this->assertStringEndsWith('browser.js?ver=' . self::VERSION, $config['emoji']['scriptUrl']);
    }

    public function test_the_loader_reaches_the_vendored_build(): void
    {
        $boot = $this->config->loader();

        $this->assertSame(self::assetVersion(), $boot['ver']);
        $this->assertSame('/wp-admin/admin-ajax.php', $boot['ajaxUrl']);
        $this->assertSame(TokenMintEndpoint::ACTION, $boot['action']);
        $this->assertSame('/wp-admin/admin-ajax.php?action=rest-nonce', $boot['nonceUrl']);
        $this->assertSame('quelora_li', $boot['hint']);
        foreach (['quelora.js', 'css/quelora.min.css', 'worker/queloraWorker.js', 'locales/en/common.json'] as $file) {
            $this->assertFileExists(QUELORA_COMMENTS_DIR . 'widget/' . $file);
        }
    }

    /**
     * D146: while the thread is in the page, a listing's comment button leads to the post (`goTo` over the saved
     * value); off, the saved value applies again and is never changed.
     */
    public function test_the_thread_in_the_page_turns_navigate_to_entity_on(): void
    {
        $this->assertSame(['entityConfig' => ['shareUsesHref' => true]], $this->config->widget()['overrides']);

        $this->setThreadDisplay('inline_desktop');
        $on = $this->config->widget();
        $this->assertSame(['shareUsesHref' => true, 'goTo' => true], $on['overrides']['entityConfig']);
        $this->assertNotTrue(
            $on['bootstrapConfig']['entityConfig']['goTo'] ?? null,
            'The saved value is left as it is.'
        );

        $this->setThreadDisplay('drawer');
        $this->assertSame(['entityConfig' => ['shareUsesHref' => true]], $this->config->widget()['overrides']);
    }

    /**
     * D146: in local mode the body carries `thread` with the comments box's height while the thread is in the page,
     * and no `thread` key in the drawer; the overrides never carry it (cloud mode does, WidgetCloudModeTest).
     */
    public function test_the_thread_in_the_page_sends_the_box_height_in_the_body(): void
    {
        $this->assertArrayNotHasKey('thread', $this->config->widget()['bootstrapConfig']);

        $this->setThreadDisplay('inline_desktop');
        $on = $this->config->widget();
        $this->assertSame(['inlineDesktop' => true, 'inlineMaxHeight' => 640], $on['bootstrapConfig']['thread']);
        $this->assertArrayNotHasKey('thread', $on['overrides']);

        $this->setThreadDisplay('inline_desktop', 1040);
        $this->assertSame(1040, $this->config->widget()['bootstrapConfig']['thread']['inlineMaxHeight']);

        $this->setThreadDisplay('drawer');
        $this->assertArrayNotHasKey('thread', $this->config->widget()['bootstrapConfig']);
    }

    public function test_the_inline_config_cannot_close_its_script(): void
    {
        update_option('blogname', '</script><script>alert(1)</script>');
        add_filter('login_url', static fn (): string => 'https://example.test/login?a=1&b=</script>');

        $script = $this->config->script();

        $this->assertStringNotContainsString('</script', $script);
        $this->assertStringNotContainsString('&b', $script);
    }
}
