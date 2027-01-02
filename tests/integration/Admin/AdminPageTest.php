<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Admin;

use Quelora\Comments\Admin\AdminMenu;
use Quelora\Comments\Admin\App\AdminAssets;
use Quelora\Comments\Admin\App\AdminBootstrap;
use Quelora\Comments\Admin\App\AdminPage;
use Quelora\Comments\Admin\Notices\UserNotices;
use Quelora\Comments\Admin\Status\ClosedComments;
use Quelora\Comments\Admin\StatusPage;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Sync\CloudSyncPause;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\SetupState;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_UnitTestCase;
use WPDieException;

/**
 * The Quelora menu and the page hosting the admin app: who sees which entry, the page's markup, and the app's
 * assets and bootstrap data.
 */
final class AdminPageTest extends WP_UnitTestCase
{
    private string $pluginDir = '';

    public function set_up(): void
    {
        parent::set_up();
        // The menu API lives in wp-admin, which the test suite does not load; the menu globals outlive a test.
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $GLOBALS['menu'] = [];
        $GLOBALS['submenu'] = [];
        $GLOBALS['wp_scripts'] = null;
        $GLOBALS['wp_styles'] = null;
        $this->pluginDir = sys_get_temp_dir() . '/quelora-admin-' . wp_generate_password(8, false) . '/';
        mkdir($this->pluginDir . 'build', 0777, true);
    }

    public function tear_down(): void
    {
        $build = $this->pluginDir . 'build/';
        foreach (glob($build . '*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($build);
        rmdir($this->pluginDir);
        $GLOBALS['wp_scripts'] = null;
        $GLOBALS['wp_styles'] = null;
        parent::tear_down();
    }

    public function test_the_menu_is_quelora_with_the_entry_comments(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $menu = $this->menu();
        $menu->addMenu();

        $entry = $this->menuEntry();
        $this->assertNotNull($entry);
        $this->assertSame(['Quelora', AdminPage::CAPABILITY], array_slice($entry, 0, 2));
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $entry[2], 'WordPress recolors an SVG icon.');
        $this->assertSame(
            [AdminPage::SLUG, StatusPage::SLUG],
            $this->submenuSlugs(),
            'WordPress finds the Status page, and who may open it, among the entries.'
        );

        $this->assertNotFalse(has_action('admin_head', [$menu, 'tidyEntries']), 'Before the menu is printed.');
        $menu->tidyEntries();

        $this->assertSame([AdminPage::SLUG], $this->submenuSlugs());
        $this->assertSame(['Comments'], $this->submenuLabels());
    }

    public function test_the_entry_returns_when_wordpress_dropped_it_for_being_the_only_one(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $menu = $this->menu();
        $menu->addMenu();
        $this->assertSame([AdminPage::SLUG], $this->submenuSlugs(), 'No Status page for a moderator.');
        // What wp-admin/includes/menu.php does to a single entry that opens the same page as its menu.
        unset($GLOBALS['submenu'][AdminPage::SLUG]);

        $menu->tidyEntries();

        $this->assertSame(['Comments'], $this->submenuLabels());
    }

    public function test_the_bootstrap_names_the_apps_own_sections_and_the_cloud_dashboard_in_cloud_mode(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $options = new WordPressOptionStore();
        $bootstrap = new AdminBootstrap(
            '1.2.3',
            new SetupState($options),
            null,
            static fn (): array => ['gamification'],
            new CloudMode($options),
            new CloudStatus($options)
        );
        (new CloudStatus($options))->recordIntegration([], '1', 'https://cloud-dashboard.example.test');

        $local = $bootstrap->data();
        $this->assertSame(['gamification'], $local['appScreens']);
        $this->assertSame(
            untrailingslashit((string) wp_upload_dir(null, false)['baseurl']) . '/quelora-comments',
            $local['gamificationAssetBaseUrl']
        );
        $this->assertSame(['local', null], [$local['mode'], $local['cloudDashboardUrl']], 'No link in local mode.');

        update_option(OptionNames::MODE, CloudMode::CLOUD);
        $cloud = $bootstrap->data();
        $this->assertSame(
            ['cloud', 'https://cloud-dashboard.example.test'],
            [$cloud['mode'], $cloud['cloudDashboardUrl']]
        );

        $this->assertArrayNotHasKey(
            'mode',
            (new AdminBootstrap('1.2.3', new SetupState($options)))->data(),
            'The post editors\' bootstrap has no sections to link.'
        );
    }

    public function test_the_bootstrap_carries_the_users_notices_and_the_clouds_refusal(): void
    {
        $user = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($user);
        $options = new WordPressOptionStore();
        $bootstrap = new AdminBootstrap(
            '1.2.3',
            new SetupState($options),
            null,
            null,
            new CloudMode($options),
            new CloudStatus($options),
            new CloudSyncPause($options, static fn (): int => 1800000000),
            new UserNotices('1.2.3')
        );
        update_option(OptionNames::CLOUD_SYNC_PAUSED, ['at' => 1800000000, 'code' => 'quelora_cloud_auth']);

        $local = $bootstrap->data();
        $this->assertNull($local['cloudProblem'], 'A pause matters in cloud mode only.');
        $this->assertSame(
            [
                'promotionDismissed' => false,
                'reviewDue' => false,
                'whatsNew' => ['version' => '1.2.3', 'seen' => '1.2.3', 'unseen' => false],
            ],
            $local['notices'],
            'The first visit records the version: no "What\'s new" for a new user.'
        );

        update_option(OptionNames::MODE, CloudMode::CLOUD);
        (new UserNotices('1.2.3'))->dismiss($user, UserNotices::PROMOTION);
        $cloud = $bootstrap->data();
        $this->assertSame('quelora_cloud_auth', $cloud['cloudProblem']);
        $this->assertTrue($cloud['notices']['promotionDismissed']);
    }

    public function test_a_moderator_sees_the_app_only(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $this->menu()->addMenu();
        $html = $this->render($this->page(true));

        $this->assertSame([AdminPage::SLUG], $this->submenuSlugs(), 'No Status page.');
        $this->assertStringContainsString('<h1 class="wp-heading-inline">Quelora Comments</h1>', $html);
        $this->assertStringContainsString(
            '<hr class="wp-header-end"><div id="quelora-comments-root"></div>',
            $html,
            'Admin notices go after the static header, outside the element React manages.'
        );
    }

    public function test_a_subscriber_is_refused(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));
        $this->menu()->addMenu();

        // WordPress drops a top-level entry the user cannot reach when it prints the menu; the submenu is checked here.
        $this->assertSame([], $this->submenuSlugs());
        $this->expectException(WPDieException::class);
        $this->render($this->page(true));
    }

    public function test_the_entry_is_highlighted_on_every_page_of_the_menu(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $this->menu()->addMenu();

        $this->assertSame(AdminPage::SLUG, apply_filters('submenu_file', null, AdminPage::SLUG));
        $this->assertSame(AdminPage::SLUG, apply_filters('submenu_file', StatusPage::SLUG, AdminPage::SLUG));
        $this->assertSame('edit.php', apply_filters('submenu_file', 'edit.php', 'edit.php'), 'Other menus untouched.');
    }

    public function test_the_bootstrap_links_the_status_page_and_says_what_is_closed_to_administrators(): void
    {
        $options = new WordPressOptionStore();
        $onlyPosts = new EnabledPostTypes($options, static fn (string $type): bool => 'post' === $type);
        $closed = new ClosedComments($onlyPosts);
        $page = new AdminBootstrap(
            '1.2.3',
            new SetupState($options),
            null,
            null,
            null,
            null,
            null,
            null,
            $closed
        );
        $editors = new AdminBootstrap('1.2.3', new SetupState($options));
        self::factory()->post->create(['comment_status' => 'closed']);

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $administrator = $page->data();
        $this->assertSame(admin_url('admin.php?page=' . StatusPage::SLUG), $administrator['statusUrl']);
        $this->assertTrue($administrator['commentsClosed']['published'] ?? null);
        $this->assertArrayNotHasKey('commentsClosed', $editors->data(), 'The post editors do not say it.');

        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $moderator = $page->data();
        $this->assertArrayNotHasKey('statusUrl', $moderator);
        $this->assertArrayNotHasKey('commentsClosed', $moderator);
    }

    public function test_the_page_says_when_the_app_is_not_built(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $page = $this->page(false);

        $html = $this->render($page);
        $page->load();

        $this->assertStringContainsString('The admin app is not built', $html);
        $this->assertStringNotContainsString('quelora-comments-root', $html);
        $this->assertFalse(wp_script_is(AdminAssets::HANDLE, 'enqueued'));
    }

    public function test_the_app_is_enqueued_with_its_bootstrap_data(): void
    {
        $user = self::factory()->user->create(['role' => 'editor', 'display_name' => 'Eve Editor']);
        wp_set_current_user($user);
        update_option('blogname', 'Site </script><script>alert(1)</script>');
        // A site that is set up (the test site's own activation marked it as new).
        delete_option(OptionNames::SETUP_PENDING);

        $this->page(true)->load();

        $script = wp_scripts()->query(AdminAssets::HANDLE);
        $this->assertNotFalse($script);
        $this->assertSame('https://example.test/plugin/build/admin-app.js', $script->src);
        $this->assertSame(['react', 'react-dom', 'react-jsx-runtime', 'wp-element'], $script->deps);
        $this->assertSame('abc123', $script->ver);
        $this->assertTrue(wp_style_is(AdminAssets::HANDLE, 'enqueued'));

        $inline = implode("\n", (array) wp_scripts()->get_data(AdminAssets::HANDLE, 'before'));
        $this->assertStringNotContainsString('</script>', $inline, 'A site name cannot close the inline script.');
        $this->assertSame(1, preg_match('/window\.QueloraCommentsAdmin = (\{.*\});/', $inline, $match));
        $data = json_decode($match[1], true);
        $this->assertIsArray($data);
        $this->assertSame(rest_url('quelora/v1/admin/'), $data['restRoot']);
        $this->assertSame(1, wp_verify_nonce($data['nonce'], 'wp_rest'));
        $this->assertSame(['id' => $user, 'displayName' => 'Eve Editor'], $data['user']);
        $this->assertSame(['manage_options' => false, 'moderate_comments' => true], $data['caps']);
        $this->assertSame('Site </script><script>alert(1)</script>', $data['site']['name']);
        $this->assertSame('1.2.3', $data['version']);
        $this->assertTrue($data['configured']);
        $this->assertSame(
            [
                'loginUrl' => wp_login_url(),
                'registrationUrl' => wp_registration_url(),
                'canRegister' => false,
                'settingsUrl' => admin_url('options-general.php'),
            ],
            $data['auth']
        );
    }

    /**
     * The menu the loaded plugin hooked on `admin_menu`.
     */
    private function menu(): AdminMenu
    {
        global $wp_filter;
        foreach ($wp_filter['admin_menu']->callbacks ?? [] as $callbacks) {
            foreach ($callbacks as $callback) {
                $function = $callback['function'];
                if (is_array($function) && $function[0] instanceof AdminMenu) {
                    return $function[0];
                }
            }
        }
        $this->fail('The plugin hooks its menu on admin_menu.');
    }

    /**
     * A page whose plugin folder is the test's, with or without a build.
     */
    private function page(bool $built): AdminPage
    {
        if ($built) {
            file_put_contents(
                $this->pluginDir . 'build/admin-app.asset.php',
                "<?php return array('dependencies' => array('react', 'react-dom', 'react-jsx-runtime', 'wp-element'),"
                . " 'version' => 'abc123');"
            );
        }

        return new AdminPage(
            new AdminAssets(
                $this->pluginDir,
                'https://example.test/plugin/',
                new AdminBootstrap('1.2.3', new SetupState(new WordPressOptionStore()))
            )
        );
    }

    private function render(AdminPage $page): string
    {
        ob_start();
        try {
            $page->render();
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /**
     * Title, capability and icon of the plugin's top-level menu entry, or null when there is none.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    private function menuEntry(): ?array
    {
        foreach ($GLOBALS['menu'] ?? [] as $item) {
            if (AdminPage::SLUG === ($item[2] ?? null)) {
                return [(string) $item[0], (string) $item[1], (string) $item[6]];
            }
        }

        return null;
    }

    /**
     * Slugs of the plugin's submenu entries the current user was given.
     *
     * @return list<string>
     */
    private function submenuSlugs(): array
    {
        return array_values(array_map(
            static fn (array $item): string => (string) $item[2],
            $GLOBALS['submenu'][AdminPage::SLUG] ?? []
        ));
    }

    /**
     * Labels of the plugin's submenu entries the current user was given.
     *
     * @return list<string>
     */
    private function submenuLabels(): array
    {
        return array_values(array_map(
            static fn (array $item): string => (string) $item[0],
            $GLOBALS['submenu'][AdminPage::SLUG] ?? []
        ));
    }
}
