<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Mode;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\CloudConfigVersion;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\CloudTokenKey;
use Quelora\Comments\Cloud\CloudWidget;
use Quelora\Comments\Cloud\Connection\CloudConnection;
use Quelora\Comments\Cloud\Connection\CloudConnectionStore;
use Quelora\Comments\Cloud\Connection\CloudDevOverrides;
use Quelora\Comments\Cloud\ModeTokenKey;
use Quelora\Comments\Domain\Identity\TokenKey;
use Quelora\Comments\Domain\Identity\TokenKeyUnavailable;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\FixedKeySource;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;

/**
 * What the page and the token mint read of cloud mode (specs/cloud-mode.md §5): options only, the development
 * override honoured, nothing of the cloud before the switch.
 */
final class CloudWidgetTest extends TestCase
{
    private InMemoryOptionStore $options;

    private string $environment = 'production';

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
    }

    public function testTheWidgetTalksToTheCloudOnlyInCloudModeWithAKnownUrl(): void
    {
        self::assertNull($this->widget()->apiUrl(), 'Not connected.');
        $this->connect();
        self::assertNull($this->widget()->apiUrl(), 'Connected, still local.');
        $this->options->values[OptionNames::MODE] = CloudMode::MIGRATING;
        self::assertNull($this->widget()->apiUrl(), 'Visitors stay on the site while the data moves.');
        $this->options->values[OptionNames::MODE] = CloudMode::CLOUD;
        self::assertSame(MockCloud::PUBLIC_API, $this->widget()->apiUrl());
        $this->options->values[OptionNames::CLOUD_API_URL] = '';
        self::assertNull($this->widget()->apiUrl(), 'No URL: the widget keeps the site.');
    }

    public function testTheDevelopmentOverrideIsTheWidgetsUrlOnDevelopmentSites(): void
    {
        $this->connect();
        $this->options->values[OptionNames::MODE] = CloudMode::CLOUD;
        $this->options->values[OptionNames::CLOUD_DEV] = '{"publicApiUrl":"https://api.cloud.test"}';

        self::assertSame(MockCloud::PUBLIC_API, $this->widget()->apiUrl());
        $this->environment = 'development';
        self::assertSame('https://api.cloud.test', $this->widget()->apiUrl());
    }

    public function testTheConfigVersionChangesAtEachBump(): void
    {
        $bytes = ["\x00\x00\x00\x01", "\x00\x00\x00\x01", "\x00\x00\x00\x02"];
        $version = new CloudConfigVersion($this->options, static function () use (&$bytes): string {
            return (string) array_shift($bytes);
        });
        $widget = new CloudWidget(new CloudMode($this->options), $this->store(), $version, '1.2.3');

        self::assertSame('1.2.3-cloud-0', $widget->configVersion());
        $version->bump();
        self::assertSame('1.2.3-cloud-00000001', $widget->configVersion());
        $version->bump();
        self::assertSame('1.2.3-cloud-00000002', $widget->configVersion(), 'Never the previous value.');
        self::assertSame([], $bytes);
    }

    public function testTokensAreSignedWithTheKeyOfTheMode(): void
    {
        $this->connect();
        $local = new class implements TokenKey {
            public function secret(): Secret
            {
                return Secret::of('local-secret');
            }

            public function issuer(): string
            {
                return 'https://site.example.test/wp-json/quelora/v1';
            }
        };
        $key = new ModeTokenKey(new CloudMode($this->options), $local, new CloudTokenKey($this->store()));

        self::assertSame('local-secret', $key->secret()->reveal());
        self::assertSame('https://site.example.test/wp-json/quelora/v1', $key->issuer());
        $this->options->values[OptionNames::MODE] = CloudMode::CLOUD;
        self::assertSame(MockCloud::WIDGET_SECRET, $key->secret()->reveal());
        self::assertSame(MockCloud::PUBLIC_API, $key->issuer());
    }

    public function testWithoutAWidgetSecretCloudTokensCannotBeSigned(): void
    {
        $this->connect(Secret::none());
        $this->expectException(TokenKeyUnavailable::class);

        (new CloudTokenKey($this->store()))->secret();
    }

    private function connect(?Secret $widgetSecret = null): void
    {
        $this->store()->save(new CloudConnection(
            MockCloud::CID,
            MockCloud::DASHBOARD,
            MockCloud::PUBLIC_API,
            null,
            $widgetSecret ?? Secret::of(MockCloud::WIDGET_SECRET)
        ));
    }

    private function widget(): CloudWidget
    {
        return new CloudWidget(
            new CloudMode($this->options),
            $this->store(),
            new CloudConfigVersion($this->options),
            '1.2.3'
        );
    }

    private function store(): CloudConnectionStore
    {
        return new CloudConnectionStore(
            $this->options,
            new SecretCipher(FixedKeySource::vectorKey()),
            new CloudDevOverrides($this->options, fn (): string => $this->environment)
        );
    }
}
