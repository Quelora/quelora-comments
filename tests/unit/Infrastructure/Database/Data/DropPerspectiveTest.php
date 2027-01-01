<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Database\Data;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Database\Data\DropPerspective;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Tests\Unit\Doubles\FixedKeySource;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;

final class DropPerspectiveTest extends TestCase
{
    private InMemoryOptionStore $options;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
    }

    public function testItIsTheFifteenthMigration(): void
    {
        $this->assertSame(15, (new DropPerspective($this->options))->version());
    }

    public function testASiteThatUsedPerspectiveLosesItsKeyAndStopsScoring(): void
    {
        $cipher = new SecretCipher(FixedKeySource::vectorKey());
        $this->store([
            'toxicity' => [
                'enabled' => true,
                'provider' => 'Perspective',
                'thresholds' => ['toxicity' => 0.7],
                'apiKeyCipher' => $cipher->encrypt('legacy-perspective-key'),
                'providerDetails' => [
                    'Perspective' => ['apiKeyCipher' => $cipher->encrypt('perspective-key'), 'url' => ''],
                    'Detoxifi' => ['url' => ''],
                ],
            ],
            'giphy' => ['apiKeyCipher' => $cipher->encrypt('giphy-key')],
        ]);

        (new DropPerspective($this->options))->up();

        $this->assertSame(
            [
                'enabled' => false,
                'provider' => 'Detoxifi',
                'thresholds' => ['toxicity' => 0.7],
                'providerDetails' => ['Detoxifi' => ['url' => '']],
            ],
            $this->stored()['toxicity']
        );
        $settings = (new SiteSettingsStore($this->options, $cipher))->load();
        $this->assertSame('giphy-key', $settings->giphy()->apiKey()->reveal(), 'The other keys still decrypt.');
    }

    public function testAConfigurationWithoutAProviderUsedPerspective(): void
    {
        $this->store(['toxicity' => ['enabled' => true, 'apiKeyCipher' => 'aa:bb', 'url' => 'https://x.test']]);

        (new DropPerspective($this->options))->up();

        $this->assertSame(['toxicity' => ['enabled' => false, 'provider' => 'Detoxifi']], $this->stored());
    }

    public function testASiteThatUsesDetoxifiKeepsScoring(): void
    {
        $this->store(['toxicity' => [
            'enabled' => true,
            'provider' => 'Detoxifi',
            'providerDetails' => [
                'Perspective' => ['apiKeyCipher' => 'aa:bb', 'url' => ''],
                'Detoxifi' => ['apiKeyCipher' => 'cc:dd', 'url' => 'https://detoxifi.example.test'],
            ],
        ]]);

        (new DropPerspective($this->options))->up();

        $this->assertSame(
            ['toxicity' => [
                'enabled' => true,
                'provider' => 'Detoxifi',
                'providerDetails' => [
                    'Detoxifi' => ['apiKeyCipher' => 'cc:dd', 'url' => 'https://detoxifi.example.test'],
                ],
            ]],
            $this->stored()
        );
    }

    public function testRunningItAgainWritesNothing(): void
    {
        $this->store(['toxicity' => ['enabled' => true, 'provider' => 'Perspective']]);
        $migration = new DropPerspective($this->options);
        $migration->up();
        $once = $this->options->values[OptionNames::SETTINGS];
        // A write would set the flag again.
        $this->options->autoload[OptionNames::SETTINGS] = false;

        $migration->up();

        $this->assertSame($once, $this->options->values[OptionNames::SETTINGS]);
        $this->assertFalse($this->autoloaded(), 'Nothing was written.');
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function untouched(): iterable
    {
        yield 'no configuration yet' => [null];
        yield 'an empty configuration' => ['{}'];
        yield 'no toxicity module' => ['{"giphy":{"enabled":true}}'];
        yield 'Detoxifi alone' => ['{"toxicity":{"enabled":true,"provider":"Detoxifi"}}'];
        yield 'a module that is not an object' => ['{"toxicity":"on"}'];
        yield 'an option that is not JSON' => ['not json'];
    }

    /**
     * @dataProvider untouched
     */
    public function testAConfigurationWithoutPerspectiveIsLeftAsItIs(?string $stored): void
    {
        if (null !== $stored) {
            $this->options->set(OptionNames::SETTINGS, $stored, true);
        }
        $before = $this->options->values;

        (new DropPerspective($this->options))->up();

        $this->assertSame($before, $this->options->values);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function store(array $settings): void
    {
        $this->options->set(OptionNames::SETTINGS, (string) json_encode($settings), true);
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        return (array) json_decode((string) $this->options->values[OptionNames::SETTINGS], true);
    }

    private function autoloaded(): bool
    {
        return $this->options->autoload[OptionNames::SETTINGS];
    }
}
