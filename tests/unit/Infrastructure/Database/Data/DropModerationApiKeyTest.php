<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Database\Data;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Database\Data\DropModerationApiKey;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Tests\Unit\Doubles\FixedKeySource;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;

/**
 * Migration 14 (WordPress.org review of 2026-12-27): the AI moderation key an earlier version stored is deleted
 * from the site configuration, the rest of it is left as it is, and running it again changes nothing.
 */
final class DropModerationApiKeyTest extends TestCase
{
    private InMemoryOptionStore $options;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
    }

    public function testItIsTheFourteenthMigration(): void
    {
        $this->assertSame(14, (new DropModerationApiKey($this->options))->version());
    }

    public function testTheStoredKeyIsDeletedAndTheRestIsKept(): void
    {
        $cipher = new SecretCipher(FixedKeySource::vectorKey());
        $stored = [
            'moderation' => [
                'enabled' => true,
                'provider' => 'OpenAI',
                'apiKeyCipher' => $cipher->encrypt('sk-moderation-plaintext'),
                'apiKey' => 'sk-written-around-the-store',
                'prompt' => 'Check {text}',
                'configJson' => ['model' => 'gpt-6-luna', 'timeout' => 5000],
                'failClosed' => true,
                'threadModeration' => true,
            ],
            'giphy' => ['apiKeyCipher' => $cipher->encrypt('giphy-key')],
            'thread' => ['display' => 'drawer'],
        ];
        $this->options->set(OptionNames::SETTINGS, (string) json_encode($stored), true);

        (new DropModerationApiKey($this->options))->up();

        $after = json_decode((string) $this->options->values[OptionNames::SETTINGS], true);
        unset($stored['moderation']['apiKeyCipher'], $stored['moderation']['apiKey']);
        $this->assertSame($stored, $after);
        $this->assertStringNotContainsString('apiKey', (string) json_encode($after['moderation']));
        $this->assertTrue($this->options->autoload[OptionNames::SETTINGS]);
        $settings = (new SiteSettingsStore($this->options, $cipher))->load();
        $this->assertSame('giphy-key', $settings->giphy()->apiKey()->reveal(), 'The other keys still decrypt.');
        $this->assertTrue($settings->moderation()->failClosed());
    }

    public function testRunningItAgainWritesNothing(): void
    {
        $this->options->set(
            OptionNames::SETTINGS,
            '{"moderation":{"enabled":true,"apiKeyCipher":"00112233445566778899aabbccddeeff:00"}}',
            true
        );
        $migration = new DropModerationApiKey($this->options);
        $migration->up();
        $once = $this->options->values[OptionNames::SETTINGS];
        $this->assertSame('{"moderation":{"enabled":true}}', $once);
        // A write would set the flag again.
        $this->options->autoload[OptionNames::SETTINGS] = false;

        $migration->up();

        $this->assertSame($once, $this->options->values[OptionNames::SETTINGS]);
        $this->assertFalse($this->autoloaded(), 'Nothing was written.');
    }

    private function autoloaded(): bool
    {
        return $this->options->autoload[OptionNames::SETTINGS];
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function untouched(): iterable
    {
        yield 'no configuration yet' => [null];
        yield 'an empty configuration' => ['{}'];
        yield 'no moderation module' => ['{"giphy":{"enabled":true}}'];
        yield 'a moderation module without a key' => ['{"moderation":{"enabled":true,"prompt":"p"}}'];
        yield 'a module that is not an object' => ['{"moderation":"on"}'];
        yield 'an option that is not JSON' => ['not json'];
    }

    /**
     * @dataProvider untouched
     */
    public function testAConfigurationWithoutTheKeyIsLeftAsItIs(mixed $stored): void
    {
        if (null !== $stored) {
            $this->options->set(OptionNames::SETTINGS, $stored, true);
        }
        $before = $this->options->values;

        (new DropModerationApiKey($this->options))->up();

        $this->assertSame($before, $this->options->values);
    }

    public function testAModuleThatHeldOnlyTheKeyIsRemoved(): void
    {
        $stored = '{"moderation":{"apiKeyCipher":"x"},"giphy":{"enabled":true}}';
        $this->options->set(OptionNames::SETTINGS, $stored, true);

        (new DropModerationApiKey($this->options))->up();

        $this->assertSame('{"giphy":{"enabled":true}}', $this->options->values[OptionNames::SETTINGS]);
    }
}
