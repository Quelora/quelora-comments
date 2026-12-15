<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions;

use Quelora\Comments\Admin\AdminMenu;
use Quelora\Comments\Admin\App\AdminAssets;
use Quelora\Comments\Admin\App\AdminBootstrap;
use Quelora\Comments\Admin\App\AdminPage;
use Quelora\Comments\Admin\App\AdminTabs;
use Quelora\Comments\Admin\StatusPage;
use Quelora\Comments\Extensions\AdminScreen;
use Quelora\Comments\Extensions\ExtensionHooks;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Settings\SetupState;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use ReflectionProperty;
use WP_UnitTestCase;

/**
 * The admin screen slot (specs/gamification.md §11.1 item 9): an extension's section gets a submenu entry after the
 * plugin's, for the users with its capability, its script is loaded before the app's, and the app learns of it from
 * the bootstrap data (`screens`). Without an extension the bootstrap has no `screens`.
 */
final class ExtensionAdminScreenTest extends WP_UnitTestCase
{
    private const TAB_URL = 'admin.php?page=quelora-comments&tab=';

    private string $pluginDir = '';

    private ExtensionPoints $points;

    public function set_up(): void
    {
        parent::set_up();
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $GLOBALS['menu'] = [];
        $GLOBALS['submenu'] = [];
        $GLOBALS['wp_scripts'] = null;
        $GLOBALS['wp_styles'] = null;
        $this->pluginDir = sys_get_temp_dir() . '/quelora-admin-' . wp_generate_password(8, false) . '/';
        mkdir($this->pluginDir . 'build', 0777, true);
        file_put_contents(
            $this->pluginDir . 'build/admin-app.asset.php',
            "<?php return array('dependencies' => array('react'), 'version' => 'abc123');"
        );
        $this->points = new ExtensionPoints(static function (): void {
        });
        $hooks = new ExtensionHooks($this->points, 'recorder');
        $hooks->adminScreen(new AdminScreen(
            'rewards',
            'Rewards',
            AdminCapability::SETTINGS,
            'https://example.test/recorder/rewards.js',
            'https://example.test/recorder/rewards.css',
            ['wp-element'],
            '2.0.0'
        ));
        $hooks->adminScreen(new AdminScreen(
            'leaderboard',
            'Leaderboard',
            AdminCapability::CONTENT,
            'https://example.test/recorder/leaderboard.js'
        ));
    }

    public function tear_down(): void
    {
        unlink($this->pluginDir . 'build/admin-app.asset.php');
        rmdir($this->pluginDir . 'build');
        rmdir($this->pluginDir);
        $GLOBALS['wp_scripts'] = null;
        $GLOBALS['wp_styles'] = null;
        parent::tear_down();
    }

    public function test_the_sections_follow_the_plugins_in_the_menu_by_capability(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $this->menu()->addMenu();
        $admin = $this->submenuSlugs();
        $GLOBALS['submenu'] = [];
        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $this->menu()->addMenu();

        $this->assertSame(
            [
                self::TAB_URL . 'jobs',
                self::TAB_URL . 'usage',
                self::TAB_URL . 'rewards',
                self::TAB_URL . 'leaderboard',
                StatusPage::SLUG,
            ],
            array_slice($admin, -5)
        );
        $editor = $this->submenuSlugs();
        $this->assertSame(self::TAB_URL . 'leaderboard', end($editor));
        $this->assertNotContains(self::TAB_URL . 'rewards', $this->submenuSlugs(), 'Settings screens are admins\'.');
    }

    public function test_the_scripts_of_the_sections_the_user_may_open_load_before_the_app(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));

        $this->assets($this->points)->enqueue();

        $this->assertFalse(wp_script_is(AdminAssets::SCREEN_HANDLE_PREFIX . 'rewards', 'enqueued'));
        $script = wp_scripts()->query(AdminAssets::SCREEN_HANDLE_PREFIX . 'leaderboard');
        $this->assertNotFalse($script);
        $this->assertSame('https://example.test/recorder/leaderboard.js', $script->src);
        $queue = wp_scripts()->queue;
        $this->assertLessThan(
            array_search(AdminAssets::HANDLE, $queue, true),
            array_search(AdminAssets::SCREEN_HANDLE_PREFIX . 'leaderboard', $queue, true)
        );
        $data = $this->bootstrap();
        $this->assertSame(
            [
                ['slug' => 'rewards', 'label' => 'Rewards', 'cap' => 'manage_options'],
                ['slug' => 'leaderboard', 'label' => 'Leaderboard', 'cap' => 'moderate_comments'],
            ],
            $data['screens']
        );
    }

    public function test_an_administrator_gets_the_settings_sections_script_and_style(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));

        $this->assets($this->points)->enqueue();

        $script = wp_scripts()->query(AdminAssets::SCREEN_HANDLE_PREFIX . 'rewards');
        $this->assertNotFalse($script);
        $this->assertSame(['wp-element'], $script->deps);
        $this->assertSame('2.0.0', $script->ver);
        $this->assertTrue(wp_style_is(AdminAssets::SCREEN_HANDLE_PREFIX . 'rewards', 'enqueued'));
    }

    public function test_without_extensions_the_bootstrap_has_no_screens(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));

        $this->assets(new ExtensionPoints(static function (): void {
        }))->enqueue();

        $this->assertArrayNotHasKey('screens', $this->bootstrap());
        $this->assertSame([], array_values(array_filter(
            wp_scripts()->queue,
            static fn (string $handle): bool => str_starts_with($handle, AdminAssets::SCREEN_HANDLE_PREFIX)
        )));
    }

    private function assets(ExtensionPoints $points): AdminAssets
    {
        return new AdminAssets(
            $this->pluginDir,
            'https://example.test/plugin/',
            new AdminBootstrap('1.2.3', new SetupState(new WordPressOptionStore()), $points),
            $points
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function bootstrap(): array
    {
        $inline = implode("\n", (array) wp_scripts()->get_data(AdminAssets::HANDLE, 'before'));
        $this->assertSame(1, preg_match('/window\.QueloraCommentsAdmin = (\{.*\});/', $inline, $match));
        $data = json_decode($match[1], true);
        $this->assertIsArray($data);

        return $data;
    }

    /**
     * A menu with the extension's sections, around the page and status screen of the plugin the suite loaded.
     */
    private function menu(): AdminMenu
    {
        global $wp_filter;
        foreach ($wp_filter['admin_menu']->callbacks ?? [] as $callbacks) {
            foreach ($callbacks as $callback) {
                $function = $callback['function'];
                if (is_array($function) && $function[0] instanceof AdminMenu) {
                    $loaded = $function[0];
                    $page = new ReflectionProperty(AdminMenu::class, 'app');
                    $status = new ReflectionProperty(AdminMenu::class, 'status');
                    if (PHP_VERSION_ID < 80100) {
                        // Needed for a private property before PHP 8.1; deprecated since 8.5.
                        $page->setAccessible(true);
                        $status->setAccessible(true);
                    }

                    return new AdminMenu(
                        $page->getValue($loaded),
                        new AdminTabs($this->points),
                        $status->getValue($loaded)
                    );
                }
            }
        }
        $this->fail('The plugin hooks its menu on admin_menu.');
    }

    /**
     * @return list<string>
     */
    private function submenuSlugs(): array
    {
        return array_values(array_map(
            static fn (array $item): string => (string) $item[2],
            $GLOBALS['submenu'][AdminPage::SLUG] ?? []
        ));
    }
}
