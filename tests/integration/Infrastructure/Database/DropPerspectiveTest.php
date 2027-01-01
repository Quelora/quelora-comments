<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database;

use Quelora\Comments\Domain\Moderation\Toxicity\ToxicityAnalysis;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Database\Data\DropPerspective;
use Quelora\Comments\Infrastructure\Database\Migrations;
use Quelora\Comments\Infrastructure\Settings\JsonOption;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Plugin;
use WP_UnitTestCase;

/**
 * Migration 15 through the plugin's own update: a site that scored comments with Google's Perspective API, which ended
 * on 2026-12-31, loses its key and stops scoring, and every other setting and secret stays.
 */
final class DropPerspectiveTest extends WP_UnitTestCase
{
    public function test_the_step_is_the_last_migration(): void
    {
        global $wpdb;
        $migrations = Migrations::all($wpdb);
        $last = end($migrations);

        $this->assertInstanceOf(DropPerspective::class, $last);
        $this->assertSame(15, $last->version());
    }

    public function test_updating_the_plugin_removes_perspective_and_keeps_the_rest(): void
    {
        global $wpdb;
        $options = new WordPressOptionStore();
        $store = new SiteSettingsStore($options, new SecretCipher(new WordPressKeySource()));
        $store->save([
            'toxicity' => [
                'enabled' => true,
                'provider' => 'Perspective',
                'providerDetails' => ['Perspective' => ['apiKey' => 'stored-perspective-key', 'url' => '']],
            ],
            'translation' => ['enabled' => true, 'provider' => 'Google Translate', 'apiKey' => 'translation-key'],
        ]);
        $settings = new JsonOption($options, OptionNames::SETTINGS);
        $translation = $settings->read()['translation'];
        $options->set(OptionNames::SCHEMA_VERSION, 14, true);

        Plugin::create(QUELORA_COMMENTS_FILE, $wpdb)->migrateIfNeeded();

        $this->assertSame(15, (int) $options->get(OptionNames::SCHEMA_VERSION));
        $this->assertFalse($options->has(OptionNames::MIGRATION_ERROR));
        $stored = $settings->read();
        $this->assertSame($translation, $stored['translation'], 'Every other secret stays.');
        $this->assertSame('Detoxifi', $stored['toxicity']['provider']);
        $this->assertArrayNotHasKey('Perspective', $stored['toxicity']['providerDetails'] ?? []);
        $this->assertFalse(ToxicityAnalysis::runs($store->load()->module('toxicity')));
    }
}
