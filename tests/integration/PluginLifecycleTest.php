<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration;

use Quelora\Comments\Admin\MigrationErrorNotice;
use Quelora\Comments\Infrastructure\Database\Migration;
use Quelora\Comments\Infrastructure\Database\MigrationRunner;
use Quelora\Comments\Infrastructure\Database\OptionLock;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Plugin;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Activation, deactivation and migrations on `plugins_loaded`, through the hooks the plugin file registers.
 *
 * PHPUnit turns PHP notices, warnings and deprecations into errors, and WP_UnitTestCase fails on unexpected
 * _doing_it_wrong() and deprecation calls, so a passing run also proves the hooks raise none of them.
 */
final class PluginLifecycleTest extends WP_UnitTestCase
{
    private WordPressOptionStore $options;

    public function set_up(): void
    {
        parent::set_up();
        $this->options = new WordPressOptionStore();
        $this->options->delete(OptionNames::SCHEMA_VERSION);
        $this->options->delete(OptionNames::MIGRATION_ERROR);
        $this->options->delete(OptionNames::MIGRATION_RETRY_AFTER);
    }

    public function test_plugin_is_loaded(): void
    {
        $this->assertTrue(defined('QUELORA_COMMENTS_FILE'));
        $this->assertSame('1.0.1', QUELORA_COMMENTS_VERSION);
        $this->assertTrue(class_exists(Plugin::class));
    }

    public function test_activation_records_the_schema_version_silently(): void
    {
        $output = $this->captureOutput(
            static fn () => do_action('activate_' . plugin_basename(QUELORA_COMMENTS_FILE), false)
        );

        $this->assertSame('', $output);
        $this->assertTrue($this->options->has(OptionNames::SCHEMA_VERSION));
        $this->assertSame(13, (int) $this->options->get(OptionNames::SCHEMA_VERSION));
        $this->assertFalse($this->options->has(OptionNames::MIGRATION_ERROR));
    }

    public function test_activation_creates_the_client_id_and_keeps_a_valid_one(): void
    {
        global $wpdb;
        $this->options->delete(OptionNames::CLIENT_ID);

        $plugin = Plugin::create(QUELORA_COMMENTS_FILE, $wpdb);
        $plugin->activate();
        $created = $this->options->get(OptionNames::CLIENT_ID);
        Plugin::create(QUELORA_COMMENTS_FILE, $wpdb)->activate();

        $this->assertIsString($created);
        $this->assertTrue(ClientId::isValid($created), 'D72: the cloud format.');
        $this->assertSame($created, $this->options->get(OptionNames::CLIENT_ID), 'Created once.');

        // An id left by the cloud-only plugin is the site's identity there; it stays.
        $this->options->set(OptionNames::CLIENT_ID, 'QU-CLOUD123-ABCDE', true);
        Plugin::create(QUELORA_COMMENTS_FILE, $wpdb)->activate();
        $this->assertSame('QU-CLOUD123-ABCDE', $this->options->get(OptionNames::CLIENT_ID));
        $plugin->deactivate();
    }

    public function test_deactivation_is_silent_and_keeps_data(): void
    {
        do_action('activate_' . plugin_basename(QUELORA_COMMENTS_FILE), false);

        $output = $this->captureOutput(
            static fn () => do_action('deactivate_' . plugin_basename(QUELORA_COMMENTS_FILE), false)
        );

        $this->assertSame('', $output);
        $this->assertTrue($this->options->has(OptionNames::SCHEMA_VERSION));
    }

    public function test_plugins_loaded_records_a_missing_schema_version(): void
    {
        global $wpdb;

        Plugin::create(QUELORA_COMMENTS_FILE, $wpdb)->migrateIfNeeded();

        $this->assertSame(13, (int) $this->options->get(OptionNames::SCHEMA_VERSION));
    }

    public function test_failed_migration_is_reported_to_administrators_until_a_run_succeeds(): void
    {
        global $wpdb;

        $failing = new class implements Migration {
            public function version(): int
            {
                return 1;
            }

            public function up(): void
            {
                throw new RuntimeException('Synthetic <failure>');
            }
        };
        $lock = new OptionLock($wpdb, OptionNames::MIGRATION_LOCK, 60, static fn (): int => time());
        $notice = new MigrationErrorNotice($this->options);
        $plugin = new Plugin(
            QUELORA_COMMENTS_FILE,
            new MigrationRunner($this->options, $lock, [$failing]),
            $this->options,
            $notice,
            static fn (): int => time()
        );

        $plugin->migrateIfNeeded();

        $this->assertSame('Migration 1 failed: Synthetic <failure>', $this->options->get(OptionNames::MIGRATION_ERROR));
        $this->assertSame('', $this->captureOutput([$notice, 'render']), 'Hidden from users without manage_options.');

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $html = $this->captureOutput([$notice, 'render']);
        $this->assertStringContainsString('notice-error', $html);
        $this->assertStringContainsString('Synthetic &lt;failure&gt;', $html, 'The message is escaped.');
        $this->assertStringContainsString(
            'It runs again within five minutes',
            $html,
            'The notice says how the error is resolved (WordPress.org guideline 11).'
        );

        Plugin::create(QUELORA_COMMENTS_FILE, $wpdb)->activate();
        $this->assertFalse($this->options->has(OptionNames::MIGRATION_ERROR));
        $this->assertSame('', $this->captureOutput([$notice, 'render']));
    }

    /**
     * Runs the callback and returns what it printed.
     */
    private function captureOutput(callable $callback): string
    {
        ob_start();
        $callback();

        return (string) ob_get_clean();
    }
}
