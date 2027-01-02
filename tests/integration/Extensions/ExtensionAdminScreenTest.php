<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions;

use Quelora\Comments\Admin\App\AdminAssets;
use Quelora\Comments\Admin\App\AdminBootstrap;
use Quelora\Comments\Extensions\AdminScreen;
use Quelora\Comments\Extensions\ExtensionHooks;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Settings\SetupState;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_UnitTestCase;

/**
 * The admin screen slot (specs/gamification.md §11.1 item 9): an extension's section has its script loaded before
 * the app's, for the users with its capability, and the app learns of it, for its tab bar, from the bootstrap data
 * (`screens`). Without an extension the bootstrap has no `screens`.
 */
final class ExtensionAdminScreenTest extends WP_UnitTestCase
{
    private string $pluginDir = '';

    private ExtensionPoints $points;

    public function set_up(): void
    {
        parent::set_up();
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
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
}
