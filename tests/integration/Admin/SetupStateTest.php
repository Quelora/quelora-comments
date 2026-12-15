<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Admin;

use Quelora\Comments\Admin\App\AdminBootstrap;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\SetupState;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;

/**
 * Whether the site is configured (SetupState, specs/admin-ui-porting.md T19): a new site waits for the setup wizard,
 * a site set up before the wizard existed does not, and the wizard's save (S3) completes the setup; the admin app
 * reads the state from its bootstrap data.
 */
final class SetupStateTest extends AdminRoutesTestCase
{
    private WordPressOptionStore $options;

    public function set_up(): void
    {
        parent::set_up();
        $this->options = new WordPressOptionStore();
        $this->options->delete(OptionNames::SETUP_PENDING);
        $this->options->delete(OptionNames::MIGRATION_ERROR);
        $this->options->delete(OptionNames::MIGRATION_RETRY_AFTER);
    }

    public function test_a_new_site_waits_for_the_wizard(): void
    {
        $this->options->delete(OptionNames::SCHEMA_VERSION);

        do_action('activate_' . plugin_basename(QUELORA_COMMENTS_FILE), false);

        $this->assertTrue($this->options->has(OptionNames::SCHEMA_VERSION));
        $this->assertFalse((new SetupState($this->options))->isConfigured());
        $this->logIn('administrator');
        $this->assertFalse($this->bootstrap()['configured']);
    }

    public function test_a_new_site_of_a_network_waits_for_the_wizard_after_its_first_request(): void
    {
        global $wpdb;
        $this->options->delete(OptionNames::SCHEMA_VERSION);

        Plugin::create(QUELORA_COMMENTS_FILE, $wpdb)->migrateIfNeeded();

        $this->assertFalse((new SetupState($this->options))->isConfigured());
    }

    public function test_a_site_set_up_before_the_wizard_existed_is_configured_after_the_upgrade(): void
    {
        global $wpdb;
        // An installation that predates the wizard: a schema, no saved settings and no marker.
        $this->assertTrue($this->options->has(OptionNames::SCHEMA_VERSION));
        $this->options->delete(OptionNames::SETTINGS);
        // The schema is one migration behind, as after updating the plugin's files.
        $this->options->set(OptionNames::SCHEMA_VERSION, 3, true);

        Plugin::create(QUELORA_COMMENTS_FILE, $wpdb)->migrateIfNeeded();
        do_action('activate_' . plugin_basename(QUELORA_COMMENTS_FILE), false);

        $this->assertSame(13, (int) $this->options->get(OptionNames::SCHEMA_VERSION));
        $this->assertFalse($this->options->has(OptionNames::SETUP_PENDING));
        $this->logIn('administrator');
        $this->assertTrue($this->bootstrap()['configured']);
    }

    public function test_the_wizard_save_completes_the_setup(): void
    {
        (new SetupState($this->options))->markPending();
        $this->logIn('administrator');

        $response = $this->call('PATCH', '/client/local/quick-setup', [
            'siteName' => 'Example site',
            'siteUrl' => home_url(),
            'config' => [
                'entityConfig' => ['interactionPlacement' => ['deterministic' => true]],
            ],
        ]);

        $this->assertSame(200, $response->get_status());
        $this->assertFalse($this->options->has(OptionNames::SETUP_PENDING));
        $this->assertTrue($this->bootstrap()['configured']);
    }

    public function test_a_refused_save_leaves_the_setup_pending(): void
    {
        (new SetupState($this->options))->markPending();
        $this->logIn('administrator');

        $tooLong = $this->call('PATCH', '/client/local/quick-setup', ['siteName' => str_repeat('a', 51)]);
        $otherClient = $this->call('PATCH', '/client/QU-OTHER/quick-setup', ['siteName' => 'Example site']);

        $this->assertSame(400, $tooLong->get_status());
        $this->assertSame(403, $otherClient->get_status());
        $this->assertTrue($this->options->has(OptionNames::SETUP_PENDING));
    }

    public function test_a_moderator_cannot_complete_the_setup(): void
    {
        (new SetupState($this->options))->markPending();
        $this->logIn('editor');

        $response = $this->call('PATCH', '/client/local/quick-setup', ['siteName' => 'Example site']);

        $this->assertSame(403, $response->get_status());
        $this->assertTrue($this->options->has(OptionNames::SETUP_PENDING));
        // The app reads the state for every user; it sends only those who manage options to the wizard.
        $this->assertFalse($this->bootstrap()['configured']);
        $this->assertFalse($this->bootstrap()['caps']['manage_options']);
    }

    /**
     * The admin app's bootstrap data for the current user.
     *
     * @return array<string, mixed>
     */
    private function bootstrap(): array
    {
        return (new AdminBootstrap('1.2.3', new SetupState($this->options)))->data();
    }
}
