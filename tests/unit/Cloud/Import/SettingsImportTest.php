<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Import;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Import\SettingsImport;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Tests\Unit\Doubles\FixedKeySource;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;

/**
 * The settings of a package from Quelora Cloud (specs/data-model.md §15.4) as far as AI moderation goes: the cloud's
 * document carries the key of the cloud's provider, and the site, which asks WordPress's AI Client, stores none
 * (WordPress.org review of 2026-12-27).
 */
final class SettingsImportTest extends TestCase
{
    public function testTheCloudsModerationKeyIsNotImportedAndTheRestOfTheModuleIs(): void
    {
        $options = new InMemoryOptionStore();
        $store = new SiteSettingsStore($options, new SecretCipher(FixedKeySource::vectorKey()));
        $import = new SettingsImport($store, new SitePostConfigStore($options));

        $report = $import->apply([
            'config' => [
                'moderation' => [
                    'enabled' => true,
                    'provider' => 'Gemini',
                    'apiKey' => 'cloud-moderation-key',
                    'prompt' => 'Check {text}',
                    'configJson' => ['model' => 'gemini-3.1-flash-lite', 'max_tokens' => 1000],
                    'failClosed' => true,
                    'threadModeration' => false,
                ],
                'giphy' => ['apiKey' => 'cloud-giphy-key'],
            ],
        ]);

        $this->assertTrue($report['config']);
        $this->assertSame([], $report['errors']);
        $raw = (string) $options->values[OptionNames::SETTINGS];
        $this->assertStringNotContainsString('cloud-moderation-key', $raw);
        $stored = json_decode($raw, true);
        $this->assertSame(
            [
                'enabled' => true,
                'provider' => 'Gemini',
                'prompt' => 'Check {text}',
                'configJson' => ['model' => 'gemini-3.1-flash-lite', 'max_tokens' => 1000],
                'failClosed' => true,
                'threadModeration' => false,
            ],
            $stored['moderation']
        );
        $settings = $store->load();
        $this->assertFalse($settings->secret('moderation', 'apiKey')->hasValue());
        $this->assertSame('', $settings->forExport()['config']['moderation']['apiKey']->reveal());
        $this->assertSame('cloud-giphy-key', $settings->giphy()->apiKey()->reveal(), 'The other keys are imported.');
    }
}
