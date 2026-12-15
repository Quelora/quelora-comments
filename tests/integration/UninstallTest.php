<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration;

use Quelora\Comments\Admin\Notices\UserNotices;
use Quelora\Comments\Cloud\Sync\CloudProfileSync;
use Quelora\Comments\Domain\Profiles\Social\SocialAccountStore;
use Quelora\Comments\Infrastructure\Database\Schema\SchemaInstaller;
use Quelora\Comments\Infrastructure\Database\Schema\CurrentSchema;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateEventPrune;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use WP_UnitTestCase;

/**
 * Runs uninstall.php as WordPress does and checks that data is deleted only with the opt-in.
 */
final class UninstallTest extends WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        if (!defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', plugin_basename(QUELORA_COMMENTS_FILE));
        }
        update_option(OptionNames::SETTINGS, '{"language":{"default":"en"}}');
        update_option(OptionNames::POST_CONFIG, '{"comments":{}}');
        update_option(OptionNames::SCHEMA_VERSION, 0);
        // An option of the older cloud-only plugin, which this plugin must never delete.
        update_option('quelora_client_id', 'QU-TEST-0000');
    }

    public function test_without_opt_in_the_settings_are_kept(): void
    {
        delete_option(OptionNames::DELETE_DATA_ON_UNINSTALL);

        $this->runUninstall();

        $this->assertSame('{"language":{"default":"en"}}', get_option(OptionNames::SETTINGS));
        $this->assertSame('{"comments":{}}', get_option(OptionNames::POST_CONFIG));
        $this->assertNotFalse(get_option(OptionNames::SCHEMA_VERSION));
        $this->assertSame('QU-TEST-0000', get_option('quelora_client_id'));
    }

    public function test_opt_in_set_to_off_keeps_every_option(): void
    {
        update_option(OptionNames::DELETE_DATA_ON_UNINSTALL, '0');

        $this->runUninstall();

        $this->assertNotFalse(get_option(OptionNames::SETTINGS));
        $this->assertSame('0', get_option(OptionNames::DELETE_DATA_ON_UNINSTALL));
    }

    public function test_with_opt_in_the_plugin_options_are_deleted(): void
    {
        update_option(OptionNames::DELETE_DATA_ON_UNINSTALL, '1');

        $this->runUninstall();

        foreach (OptionNames::all() as $name) {
            $this->assertFalse(get_option($name), "{$name} is deleted");
        }
        $this->assertSame('QU-TEST-0000', get_option('quelora_client_id'), 'Foreign options are untouched.');
    }

    public function test_with_opt_in_the_cloud_connection_is_deleted_but_not_the_client_id(): void
    {
        $cloud = [
            OptionNames::MODE => 'local',
            OptionNames::CLOUD_DASHBOARD_API_URL => 'https://cloud-dashboard-api.example.test',
            OptionNames::CLOUD_API_URL => 'https://cloud-api.example.test',
            OptionNames::CLOUD_WIDGET_SECRET => 'synthetic-uninstall-widget-secret',
            OptionNames::CLOUD_KEY => '{"keyId":"uninstall-key","secret":"00:00"}',
            OptionNames::CLOUD_STATUS => '{}',
            OptionNames::CLOUD_DEV => '{"allowIntegrationJwt":true}',
            OptionNames::CLOUD_CONFIG_VERSION => '0a1b2c3d',
        ];
        foreach ($cloud as $name => $value) {
            update_option($name, $value);
        }
        $userId = self::factory()->user->create();
        update_user_meta($userId, CloudProfileSync::META, ['QU-TEST-0000' => ['syncedAt' => 1800000000]]);
        (new UserNotices('1.0.0'))->dismiss($userId, UserNotices::PROMOTION);
        update_option(OptionNames::DELETE_DATA_ON_UNINSTALL, '1');

        $this->runUninstall();

        foreach (array_keys($cloud) as $name) {
            $this->assertFalse(get_option($name), "{$name} is deleted");
        }
        $this->assertSame('', get_user_meta($userId, CloudProfileSync::META, true), 'The profile sync state too.');
        $this->assertFalse(get_user_option(UserNotices::OPTION, $userId), 'The dismissed notices too.');
        $this->assertSame('QU-TEST-0000', get_option(OptionNames::CLIENT_ID), 'The site keeps its identity.');
    }

    public function test_without_opt_in_the_credentials_go_and_the_rest_of_the_cloud_connection_stays(): void
    {
        delete_option(OptionNames::DELETE_DATA_ON_UNINSTALL);
        update_option(OptionNames::MODE, 'cloud');
        update_option(OptionNames::CLOUD_DASHBOARD_API_URL, 'https://cloud-dashboard-api.example.test');
        update_option(OptionNames::CLOUD_API_URL, 'https://cloud-api.example.test');
        update_option(OptionNames::CLOUD_WIDGET_SECRET, 'synthetic-uninstall-widget-secret');
        update_option(OptionNames::CLOUD_KEY, '{"keyId":"uninstall-key","secret":"00:00"}');
        update_option(OptionNames::JWT_SECRET, '00:00');
        update_option(OptionNames::SETTINGS, (string) wp_json_encode([
            'language' => ['default' => 'en', 'apiKeyCipher' => '00:01'],
            'moderation' => ['enabled' => true, 'apiKeyCipher' => '00:02'],
            'toxicity' => ['providerDetails' => ['Perspective' => ['apiKeyCipher' => '00:03', 'model' => 'm']]],
            'captcha' => ['siteKey' => 'public-site-key', 'secretKeyCipher' => '00:04'],
        ]));

        $this->runUninstall();

        foreach ([OptionNames::CLOUD_WIDGET_SECRET, OptionNames::CLOUD_KEY, OptionNames::JWT_SECRET] as $name) {
            $this->assertFalse(get_option($name), "{$name} is deleted");
        }
        $this->assertSame('cloud', get_option(OptionNames::MODE));
        $this->assertSame('https://cloud-dashboard-api.example.test', get_option(OptionNames::CLOUD_DASHBOARD_API_URL));
        $this->assertSame('https://cloud-api.example.test', get_option(OptionNames::CLOUD_API_URL));
        $this->assertSame([
            'language' => ['default' => 'en'],
            'moderation' => ['enabled' => true],
            'toxicity' => ['providerDetails' => ['Perspective' => ['model' => 'm']]],
            'captcha' => ['siteKey' => 'public-site-key'],
        ], json_decode((string) get_option(OptionNames::SETTINGS), true), 'Only the ciphers leave the settings.');
        $this->assertSame('QU-TEST-0000', get_option(OptionNames::CLIENT_ID));
    }

    public function test_without_opt_in_the_push_keys_and_the_subscriptions_made_with_them_go(): void
    {
        global $wpdb;
        delete_option(OptionNames::DELETE_DATA_ON_UNINSTALL);
        update_option(OptionNames::PUSH, '{"enabled":true,"publicKey":"synthetic-public","createdAt":1}');
        update_option(OptionNames::PUSH_PRIVATE_KEY, '00:05', false);
        $table = (new TableRegistry($wpdb->prefix))->name(TableRegistry::PUSH_SUBSCRIPTIONS);
        $wpdb->insert($table, [
            '_id' => '6b1300000000000000000001',
            'profile_id' => '6b1300000000000000000002',
            'subscription_id' => 'synthetic-subscription',
            'endpoint' => 'https://push.example.test/synthetic',
            'endpoint_hash' => hash('sha256', 'https://push.example.test/synthetic'),
            'p256dh' => 'synthetic-p256dh',
            'auth' => 'synthetic-auth',
            'platform' => 'web',
            'created_at' => '2026-12-11 00:00:00.000',
            'updated_at' => '2026-12-11 00:00:00.000',
        ]);
        $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table)));

        $this->runUninstall();

        $this->assertFalse(get_option(OptionNames::PUSH_PRIVATE_KEY), 'The VAPID private key is deleted (S-31).');
        $this->assertFalse(get_option(OptionNames::PUSH), 'Push starts off after a reinstall, with new keys.');
        $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table)));
        $this->assertSame('{"language":{"default":"en"}}', get_option(OptionNames::SETTINGS), 'The rest stays.');
    }

    public function test_with_opt_in_members_social_accounts_go(): void
    {
        global $wpdb;
        $userId = self::factory()->user->create();
        update_user_option($userId, SocialAccountStore::OPTION, ['instagram' => 'synthetic_handle']);
        update_user_option($userId, SocialAccountStore::OPTION . '_other', 'kept');
        $this->assertNotFalse(get_user_option(SocialAccountStore::OPTION, $userId));

        delete_option(OptionNames::DELETE_DATA_ON_UNINSTALL);
        $this->runUninstall();
        $this->assertNotFalse(get_user_option(SocialAccountStore::OPTION, $userId), 'No opt-in: members keep them.');

        update_option(OptionNames::DELETE_DATA_ON_UNINSTALL, '1');
        $this->runUninstall();
        wp_cache_delete($userId, 'user_meta');
        $this->assertFalse(get_user_option(SocialAccountStore::OPTION, $userId));
        $this->assertSame('kept', get_user_option(SocialAccountStore::OPTION . '_other', $userId));
        $this->assertSame('', (string) $wpdb->last_error);
    }

    public function test_on_multisite_each_site_follows_its_own_opt_in(): void
    {
        if (!is_multisite()) {
            $this->markTestSkipped('Multisite only: composer test:integration:multisite.');
        }
        delete_option(OptionNames::DELETE_DATA_ON_UNINSTALL);
        $optedIn = self::factory()->blog->create();
        switch_to_blog($optedIn);
        update_option(OptionNames::SETTINGS, '{"language":{"default":"es"}}');
        update_option(OptionNames::DELETE_DATA_ON_UNINSTALL, '1');
        restore_current_blog();

        $this->runUninstall();

        $this->assertSame(get_current_blog_id(), get_main_site_id(), 'Back on the main site.');
        $this->assertSame('{"language":{"default":"en"}}', get_option(OptionNames::SETTINGS), 'No opt-in: kept.');
        switch_to_blog($optedIn);
        $this->assertFalse(get_option(OptionNames::SETTINGS), 'Opted in: deleted.');
        $this->assertFalse(get_option(OptionNames::DELETE_DATA_ON_UNINSTALL));
        restore_current_blog();
    }

    public function test_the_cron_events_are_removed_even_without_the_opt_in(): void
    {
        delete_option(OptionNames::DELETE_DATA_ON_UNINSTALL);
        wp_schedule_event(time(), 'hourly', RateEventPrune::HOOK);
        wp_schedule_event(time(), 'daily', JobScheduler::PURGE_HOOK);

        $this->runUninstall();

        $this->assertFalse(wp_next_scheduled(RateEventPrune::HOOK));
        $this->assertFalse(wp_next_scheduled(JobScheduler::PURGE_HOOK));
        $this->assertFalse(wp_next_scheduled(JobScheduler::RUN_HOOK));
        $this->assertNotFalse(get_option(OptionNames::SETTINGS), 'The data stays.');
    }

    public function test_with_opt_in_every_table_is_dropped_and_without_it_none(): void
    {
        global $wpdb;
        $registry = new TableRegistry($wpdb->prefix);
        $this->assertContains($wpdb->prefix . 'quelora_rate_events', $registry->all(), 'Rate events too (D88).');
        $this->assertContains($wpdb->prefix . 'quelora_profile_followers', $registry->all(), 'Followers too (D89).');
        $this->assertContains($wpdb->prefix . 'quelora_profile_follow_requests', $registry->all());
        // The test framework turns DROP TABLE into DROP TEMPORARY TABLE; this test needs the real statements.
        remove_filter('query', [$this, '_drop_temporary_tables']);
        remove_filter('query', [$this, '_create_temporary_tables']);

        try {
            delete_option(OptionNames::DELETE_DATA_ON_UNINSTALL);
            $this->runUninstall();
            $this->assertSame($registry->all(), $this->existingTables($registry), 'No opt-in: every table is kept.');

            update_option(OptionNames::DELETE_DATA_ON_UNINSTALL, '1');
            $this->runUninstall();
            $this->assertSame([], $this->existingTables($registry), 'Opt-in: every table is dropped.');
        } finally {
            // Later tests rely on the tables that the plugin installed on plugins_loaded.
            (new SchemaInstaller($wpdb, $registry))->install(CurrentSchema::statements());
            add_filter('query', [$this, '_drop_temporary_tables']);
            add_filter('query', [$this, '_create_temporary_tables']);
        }
    }

    /**
     * The plugin tables that exist, in registry order.
     *
     * @return list<string>
     */
    private function existingTables(TableRegistry $registry): array
    {
        global $wpdb;
        $found = $wpdb->get_col(
            $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'quelora_') . '%')
        );

        return array_values(array_intersect($registry->all(), $found));
    }

    /**
     * Includes uninstall.php the way WordPress does after defining WP_UNINSTALL_PLUGIN.
     */
    private function runUninstall(): void
    {
        ob_start();
        include dirname(QUELORA_COMMENTS_FILE) . '/uninstall.php';
        $this->assertSame('', ob_get_clean());
    }
}
