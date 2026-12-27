<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Settings;

use Quelora\Comments\Infrastructure\Crypto\EncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_UnitTestCase;

/**
 * Covers the settings options against the WordPress options table, its cache and the site's salts.
 */
final class SettingsOptionsTest extends WP_UnitTestCase
{
    private const SECRET = 'sk-integration-plaintext';

    public function test_the_key_falls_back_to_the_auth_salt(): void
    {
        if (defined(WordPressKeySource::CONSTANT)) {
            $this->markTestSkipped('The test site defines QUELORA_COMMENTS_ENCRYPTION_KEY.');
        }

        $this->assertSame(
            EncryptionKey::fromAuthSalt(wp_salt('auth'))->bytes(),
            (new WordPressKeySource())->key()->bytes()
        );
    }

    public function test_site_settings_survive_a_reload_with_secrets_encrypted(): void
    {
        $options = new WordPressOptionStore();
        $this->siteStore($options)->save([
            'moderation' => ['enabled' => true, 'apiKey' => 'sk-a-key-of-an-earlier-version'],
            'translation' => ['enabled' => true, 'apiKey' => self::SECRET],
            'giphy' => ['searchUrl' => 'https://example.org/search'],
        ]);
        $options->forget(OptionNames::SETTINGS);

        $raw = $this->storedRow(OptionNames::SETTINGS);
        $this->assertIsString($raw['option_value']);
        $this->assertStringNotContainsString(self::SECRET, $raw['option_value']);
        $this->assertIsArray(json_decode($raw['option_value'], true), 'Stored as JSON, not PHP-serialized.');
        $this->assertContains($raw['autoload'], ['yes', 'on']);

        // A fresh store, as on the next request.
        $settings = $this->siteStore(new WordPressOptionStore())->load();
        $this->assertSame(self::SECRET, $settings->secret('translation', 'apiKey')->reveal());
        $this->assertSame('********', $settings->forBrowser()['translation']['apiKey']);
        // The AI moderation holds no key (WordPress's AI Client asks the model): one that is sent is not stored.
        $stored = json_decode($raw['option_value'], true)['moderation'];
        $this->assertArrayNotHasKey('apiKey', $stored);
        $this->assertArrayNotHasKey('apiKeyCipher', $stored);
        $this->assertSame('', $settings->forBrowser()['moderation']['apiKey']);
        $this->assertTrue($settings->moderation()->active(true));
        $this->assertSame('https://example.org/search', $settings->giphy()->searchUrl());
    }

    public function test_post_defaults_survive_a_reload(): void
    {
        $options = new WordPressOptionStore();
        (new SitePostConfigStore($options))->save(['comments' => ['allowGif' => true]]);
        (new SitePostConfigStore($options))->save(['limits' => ['comment_text' => 400]]);
        $options->forget(OptionNames::POST_CONFIG);

        $current = (new SitePostConfigStore(new WordPressOptionStore()))->current();
        $this->assertTrue($current['comments']['allowGif']);
        $this->assertSame(400, $current['limits']['comment_text']);
        $this->assertSame(
            '{"comments":{"allowGif":true},"limits":{"comment_text":400}}',
            $this->storedRow(OptionNames::POST_CONFIG)['option_value']
        );
    }

    private function siteStore(WordPressOptionStore $options): SiteSettingsStore
    {
        return new SiteSettingsStore($options, new SecretCipher(new WordPressKeySource()));
    }

    /**
     * The option's row, read past every cache.
     *
     * @return array<string, mixed>
     */
    private function storedRow(string $name): array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $name),
            ARRAY_A
        );
        $this->assertIsArray($row);

        return $row;
    }
}
