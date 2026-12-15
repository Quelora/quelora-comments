<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Sync;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Connection\CloudConnection;
use Quelora\Comments\Cloud\Connection\CloudDevOverrides;
use Quelora\Comments\Cloud\Connection\SiteKey;
use Quelora\Comments\Cloud\Http\CloudClient;
use Quelora\Comments\Cloud\Http\CloudClients;
use Quelora\Comments\Cloud\Http\CloudSigner;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Sync\CloudSyncGate;
use Quelora\Comments\Cloud\Sync\CloudSyncPause;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;
use Quelora\Comments\Tests\Unit\Doubles\TestTerms;

/**
 * The cloud sync's calls against the mock cloud with site keys (C1), a site in cloud mode.
 */
abstract class CloudSyncTestCase extends TestCase
{
    protected const NOW = 1800000000;

    protected MockCloud $cloud;

    protected InMemoryOptionStore $options;

    protected bool $connected = true;

    protected function setUp(): void
    {
        $this->cloud = (new MockCloud(self::NOW))->withSiteKeys();
        $this->options = new InMemoryOptionStore();
        TestTerms::accept($this->options);
        $this->options->values[OptionNames::MODE] = CloudMode::CLOUD;
    }

    protected function client(): CloudClient
    {
        $clients = new CloudClients(
            $this->cloud,
            new CloudSigner(static fn (): int => self::NOW, static fn (): string => 'https://site.example.test'),
            new CloudStatus($this->options),
            new CloudDevOverrides($this->options, static fn (): string => 'production'),
            static fn (): float => (float) self::NOW
        );

        return $clients->of(new CloudConnection(
            MockCloud::CID,
            MockCloud::DASHBOARD,
            MockCloud::PUBLIC_API,
            new SiteKey(MockCloud::KEY_ID, Secret::of(MockCloud::KEY_SECRET)),
            Secret::of(MockCloud::WIDGET_SECRET)
        ));
    }

    protected function pause(): CloudSyncPause
    {
        return new CloudSyncPause($this->options, static fn (): int => self::NOW);
    }

    protected function gate(): CloudSyncGate
    {
        return new CloudSyncGate(
            new CloudMode($this->options),
            fn (): ?CloudClient => $this->connected ? $this->client() : null,
            $this->pause(),
            TestTerms::of($this->options)
        );
    }

    /**
     * The requests the mock cloud received, as `METHOD path`.
     *
     * @return list<string>
     */
    protected function calls(): array
    {
        return array_map(
            static fn (array $request): string => $request['method'] . ' ' . (string) parse_url(
                $request['url'],
                PHP_URL_PATH
            ),
            $this->cloud->requests
        );
    }

    /**
     * The decoded body of a request the mock cloud received.
     *
     * @return array<mixed>
     */
    protected function body(int $index): array
    {
        return (array) json_decode((string) $this->cloud->requests[$index]['body'], true);
    }
}
