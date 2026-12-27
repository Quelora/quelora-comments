<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database;

use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Database\Data\DropModerationApiKey;
use Quelora\Comments\Infrastructure\Database\Migrations;
use Quelora\Comments\Infrastructure\Settings\JsonOption;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Plugin;
use WP_UnitTestCase;

/**
 * Migration 14 on a site that moderated with a key of its own (WordPress.org review of 2026-12-27): updating the
 * plugin deletes the stored key and keeps the rest of the module and every other secret, and running the step again
 * changes nothing.
 */
final class DropModerationApiKeyTest extends WP_UnitTestCase
{
    private WordPressOptionStore $options;

    private JsonOption $settings;

    public function set_up(): void
    {
        parent::set_up();
        $this->options = new WordPressOptionStore();
        $this->settings = new JsonOption($this->options, OptionNames::SETTINGS);
    }

    public function test_the_step_is_the_last_migration(): void
    {
        global $wpdb;
        $migrations = Migrations::all($wpdb);
        $last = end($migrations);

        $this->assertInstanceOf(DropModerationApiKey::class, $last);
        $this->assertSame(14, $last->version());
    }

    public function test_updating_the_plugin_deletes_the_key_and_keeps_the_rest(): void
    {
        global $wpdb;
        $this->siteOfAnEarlierVersion();
        $translation = $this->settings->read()['translation'];

        Plugin::create(QUELORA_COMMENTS_FILE, $wpdb)->migrateIfNeeded();

        $this->assertSame(14, (int) $this->options->get(OptionNames::SCHEMA_VERSION));
        $this->assertFalse($this->options->has(OptionNames::MIGRATION_ERROR));
        $stored = $this->settings->read();
        $this->assertSame(
            [
                'enabled' => true,
                'provider' => 'OpenAI',
                'prompt' => 'Be kind: {text}',
                'configJson' => ['model' => 'gpt-6-luna', 'timeout' => 4000],
                'failClosed' => true,
            ],
            $stored['moderation']
        );
        $this->assertSame($translation, $stored['translation'], 'Every other secret stays.');

        // The site moderates as before, now through WordPress's AI Client.
        $loaded = (new SiteSettingsStore($this->options, new SecretCipher(new WordPressKeySource())))->load();
        $this->assertTrue($loaded->moderation()->active(true));
        $this->assertSame('Be kind: {text}', $loaded->moderation()->prompt());
        $this->assertSame('sk-translation-key', $loaded->secret('translation', 'apiKey')->reveal());
    }

    public function test_running_the_step_again_changes_nothing(): void
    {
        $this->siteOfAnEarlierVersion();
        $step = new DropModerationApiKey($this->options);

        $step->up();
        $once = $this->settings->read();
        $step->up();

        $this->assertSame($once, $this->settings->read());
        $this->assertArrayNotHasKey('apiKeyCipher', $once['moderation']);
    }

    public function test_a_site_that_never_saved_its_settings_is_left_without_them(): void
    {
        $this->options->delete(OptionNames::SETTINGS);

        (new DropModerationApiKey($this->options))->up();

        $this->assertFalse($this->options->has(OptionNames::SETTINGS));
    }

    /**
     * The settings as version 1.0.2 stored them, one migration behind: the moderation module with the cipher of its
     * key next to its settings.
     */
    private function siteOfAnEarlierVersion(): void
    {
        (new SiteSettingsStore($this->options, new SecretCipher(new WordPressKeySource())))->save([
            'moderation' => [
                'enabled' => true,
                'provider' => 'OpenAI',
                'prompt' => 'Be kind: {text}',
                'configJson' => ['model' => 'gpt-6-luna', 'timeout' => 4000],
                'failClosed' => true,
            ],
            'translation' => ['enabled' => true, 'apiKey' => 'sk-translation-key'],
        ]);
        $stored = $this->settings->read();
        // A real cipher, as the earlier version wrote the moderation's.
        $stored['moderation']['apiKeyCipher'] = $stored['translation']['apiKeyCipher'];
        $this->settings->write($stored);
        $this->options->set(OptionNames::SCHEMA_VERSION, 13, true);
    }
}
