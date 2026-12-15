<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Connection;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Connection\CloudConnection;
use Quelora\Comments\Cloud\Connection\CloudConnectionStore;
use Quelora\Comments\Cloud\Connection\CloudDevOverrides;
use Quelora\Comments\Cloud\Connection\SiteKey;
use Quelora\Comments\Infrastructure\Crypto\EncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\FixedKeySource;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;

/**
 * The stored connection (specs/cloud-mode.md §2, §4.1): option names and autoload flags, secrets encrypted (D11), the
 * older plugin's plain-text secret encrypted on first read, development overrides only on development sites.
 */
final class CloudConnectionStoreTest extends TestCase
{
    private InMemoryOptionStore $options;

    private string $environment = 'production';

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
    }

    public function testNothingIsConnectedAtFirst(): void
    {
        self::assertFalse($this->store()->isConnected());
        self::assertNull($this->store()->load(MockCloud::CID));
    }

    public function testAConnectionIsSavedEncryptedAndReadBack(): void
    {
        $this->store()->save($this->connection());

        $loaded = $this->store()->load(MockCloud::CID);

        self::assertNotNull($loaded);
        self::assertNotNull($loaded->siteKey);
        self::assertSame(MockCloud::DASHBOARD, $loaded->dashboardApiUrl);
        self::assertSame(MockCloud::PUBLIC_API, $loaded->publicApiUrl);
        self::assertSame(MockCloud::KEY_ID, $loaded->siteKey->keyId);
        self::assertSame(MockCloud::KEY_SECRET, $loaded->siteKey->secret->reveal());
        self::assertSame(MockCloud::WIDGET_SECRET, $loaded->widgetSecret->reveal());
        $stored = (string) json_encode($this->options->values);
        self::assertStringNotContainsString(MockCloud::KEY_SECRET, $stored);
        self::assertStringNotContainsString(MockCloud::WIDGET_SECRET, $stored);
        self::assertSame(
            [
                OptionNames::CLOUD_KEY => false,
                OptionNames::CLOUD_WIDGET_SECRET => false,
                OptionNames::CLOUD_DASHBOARD_API_URL => false,
                OptionNames::CLOUD_API_URL => true,
            ],
            $this->options->autoload
        );
    }

    public function testTheOlderPluginsPlainSecretIsEncryptedOnFirstRead(): void
    {
        $this->options->values[OptionNames::CLOUD_DASHBOARD_API_URL] = MockCloud::DASHBOARD;
        $this->options->values[OptionNames::CLOUD_WIDGET_SECRET] = MockCloud::WIDGET_SECRET;

        $loaded = $this->store()->load(MockCloud::CID);

        self::assertSame(MockCloud::WIDGET_SECRET, $loaded?->widgetSecret->reveal());
        self::assertNull($loaded->siteKey);
        $stored = (string) $this->options->values[OptionNames::CLOUD_WIDGET_SECRET];
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}:[0-9a-f]+$/D', $stored);
        self::assertSame(MockCloud::WIDGET_SECRET, $this->store()->widgetSecret()->reveal());
    }

    public function testSecretsWrittenWithAnotherKeyReadAsMissingAndAreNamed(): void
    {
        $this->store()->save($this->connection());
        $other = new CloudConnectionStore(
            $this->options,
            new SecretCipher(new FixedKeySource(EncryptionKey::fromHex(str_repeat('ab', 32)))),
            $this->dev()
        );

        $loaded = $other->load(MockCloud::CID);

        self::assertNotNull($loaded);
        self::assertNull($loaded->siteKey);
        self::assertFalse($loaded->widgetSecret->hasValue());
        self::assertSame(['siteKey', 'widgetSecret'], $other->unreadable());
        self::assertSame([], $this->store()->unreadable());
    }

    public function testClearDeletesTheKeyTheSecretAndTheUrls(): void
    {
        $this->options->values[OptionNames::CLIENT_ID] = MockCloud::CID;
        $this->store()->save($this->connection());

        $this->store()->clear();

        self::assertFalse($this->store()->isConnected());
        self::assertSame([OptionNames::CLIENT_ID => MockCloud::CID], $this->options->values);
    }

    public function testDevelopmentOverridesApplyOnlyOnDevelopmentEnvironments(): void
    {
        $this->store()->save($this->connection());
        $this->options->values[OptionNames::CLOUD_DEV] = (string) json_encode([
            'dashboardApiUrl' => 'http://dashboard.dev.test:3001/',
            'publicApiUrl' => 'http://api.dev.test:3000',
            'allowIntegrationJwt' => true,
        ]);

        $production = $this->store()->load(MockCloud::CID);
        self::assertFalse($this->dev()->allowIntegrationJwt());
        $this->environment = 'development';
        $development = $this->store()->load(MockCloud::CID);

        self::assertSame(MockCloud::DASHBOARD, $production?->dashboardApiUrl);
        self::assertSame('http://dashboard.dev.test:3001', $development?->dashboardApiUrl);
        self::assertSame('http://api.dev.test:3000', $development->publicApiUrl);
        self::assertTrue($this->dev()->allowIntegrationJwt());
        self::assertSame(MockCloud::DASHBOARD, $this->options->values[OptionNames::CLOUD_DASHBOARD_API_URL]);
    }

    public function testTheModeIsLocalUnlessCloudOrMigrating(): void
    {
        $mode = new CloudMode($this->options);
        self::assertSame(CloudMode::LOCAL, $mode->current());

        $cases = ['cloud' => CloudMode::CLOUD, 'migrating' => CloudMode::MIGRATING, 'CLOUD' => 'local', '1' => 'local'];
        foreach ($cases as $stored => $expected) {
            $this->options->values[OptionNames::MODE] = $stored;
            self::assertSame($expected, $mode->current(), (string) $stored);
        }
    }

    private function connection(): CloudConnection
    {
        return new CloudConnection(
            MockCloud::CID,
            MockCloud::DASHBOARD,
            MockCloud::PUBLIC_API,
            new SiteKey(MockCloud::KEY_ID, Secret::of(MockCloud::KEY_SECRET)),
            Secret::of(MockCloud::WIDGET_SECRET)
        );
    }

    private function store(): CloudConnectionStore
    {
        return new CloudConnectionStore($this->options, new SecretCipher(FixedKeySource::vectorKey()), $this->dev());
    }

    private function dev(): CloudDevOverrides
    {
        return new CloudDevOverrides($this->options, fn (): string => $this->environment);
    }
}
