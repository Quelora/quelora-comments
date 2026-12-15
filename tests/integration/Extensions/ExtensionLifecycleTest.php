<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions;

use ArrayObject;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Extensions\ExtensionRegistry;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Unit\Doubles\RecordingExtension;
use Quelora\Comments\Tests\Unit\Doubles\RecordingMigration;
use WP_UnitTestCase;

/**
 * The extension registry as the plugin builds it (specs/gamification.md §11.1 item 1, §11.2): another plugin adds an
 * extension through the `quelora_comments_extensions` filter, turning it on runs its own migrations, the plugin boots
 * it on `plugins_loaded`, and uninstalling with the data opt-in removes its data. With no extension known the boot
 * reads nothing.
 */
final class ExtensionLifecycleTest extends WP_UnitTestCase
{
    /** @var ArrayObject<int, int> */
    private ArrayObject $migrated;

    private RecordingExtension $extension;

    public function set_up(): void
    {
        parent::set_up();
        $this->migrated = new ArrayObject();
        $this->extension = new RecordingExtension(RecordingExtension::ID, [new RecordingMigration(1, $this->migrated)]);
    }

    public function test_the_plugin_hooks_the_boot_after_its_migrations(): void
    {
        global $wpdb;
        $plugin = Plugin::create(QUELORA_COMMENTS_FILE, $wpdb);
        $plugin->register();

        $this->assertSame(20, has_action('plugins_loaded', [$plugin, 'bootExtensions']));
        $this->assertSame(10, has_action('plugins_loaded', [$plugin, 'migrateIfNeeded']));
    }

    public function test_with_no_extension_on_the_boot_reads_nothing(): void
    {
        global $wpdb;
        // The plugin's own extension (gamification) is known: activation or the first boot writes the switches.
        Plugin::create(QUELORA_COMMENTS_FILE, $wpdb)->bootExtensions();
        $plugin = Plugin::create(QUELORA_COMMENTS_FILE, $wpdb);
        // The autoloaded options, which WordPress loads once per request whatever the plugin does.
        wp_load_alloptions();
        $queries = $wpdb->num_queries;

        $plugin->bootExtensions();

        $this->assertSame($queries, $wpdb->num_queries);
        $this->assertSame([], get_option(OptionNames::EXTENSIONS));
    }

    public function test_an_extension_another_plugin_adds_boots_once_turned_on(): void
    {
        global $wpdb;
        $this->addExtension();

        Plugin::create(QUELORA_COMMENTS_FILE, $wpdb)->bootExtensions();
        $this->assertSame(0, $this->extension->registrations, 'Off until turned on.');

        $this->registry()->enable(RecordingExtension::ID);
        Plugin::create(QUELORA_COMMENTS_FILE, $wpdb)->bootExtensions();

        $this->assertSame([1], $this->migrated->getArrayCopy());
        $this->assertSame(1, $this->extension->installs);
        $this->assertSame(1, $this->extension->registrations);
        $this->assertSame(1, (int) get_option(OptionNames::extensionSchema(RecordingExtension::ID)));
        $this->assertSame([RecordingExtension::ID => ['enabled' => true]], get_option(OptionNames::EXTENSIONS));
    }

    public function test_uninstall_with_the_opt_in_removes_the_extensions_data(): void
    {
        $this->addExtension();
        $this->registry()->enable(RecordingExtension::ID);
        update_option(OptionNames::DELETE_DATA_ON_UNINSTALL, '1');
        if (!defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', plugin_basename(QUELORA_COMMENTS_FILE));
        }

        ob_start();
        include dirname(QUELORA_COMMENTS_FILE) . '/uninstall.php';
        $this->assertSame('', ob_get_clean());

        $this->assertSame(1, $this->extension->uninstalls);
        $this->assertFalse(get_option(OptionNames::EXTENSIONS));
        $this->assertFalse(get_option(OptionNames::extensionSchema(RecordingExtension::ID)));
    }

    public function test_uninstall_without_the_opt_in_keeps_the_extensions_data(): void
    {
        $this->addExtension();
        $this->registry()->enable(RecordingExtension::ID);
        delete_option(OptionNames::DELETE_DATA_ON_UNINSTALL);
        if (!defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', plugin_basename(QUELORA_COMMENTS_FILE));
        }

        ob_start();
        include dirname(QUELORA_COMMENTS_FILE) . '/uninstall.php';
        ob_end_clean();

        $this->assertSame(0, $this->extension->uninstalls);
        $this->assertNotFalse(get_option(OptionNames::EXTENSIONS));
    }

    private function addExtension(): void
    {
        $extension = $this->extension;
        add_filter(ExtensionRegistry::FILTER, static fn (array $extensions): array => [...$extensions, $extension]);
    }

    private function registry(): ExtensionRegistry
    {
        global $wpdb;

        return Plugin::extensions($wpdb, new WordPressOptionStore(), new ExtensionPoints(static function (): void {
        }));
    }
}
