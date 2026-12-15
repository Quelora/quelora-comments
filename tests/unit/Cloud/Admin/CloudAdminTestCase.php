<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Admin;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Admin\AdminAnswer;
use Quelora\Comments\Cloud\Admin\AdminCall;
use Quelora\Comments\Cloud\Admin\CloudAdminProxy;
use Quelora\Comments\Cloud\Connection\CloudConnection;
use Quelora\Comments\Cloud\Connection\CloudDevOverrides;
use Quelora\Comments\Cloud\Connection\SiteKey;
use Quelora\Comments\Cloud\Http\CloudClients;
use Quelora\Comments\Cloud\Http\CloudSigner;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Tests\Unit\Doubles\FakeAdminSite;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\MockCloud;
use Quelora\Comments\Tests\Unit\Doubles\MockCloudAdmin;

/**
 * The cloud adapter against the mock cloud with site keys (C1), as one admin request each.
 */
abstract class CloudAdminTestCase extends TestCase
{
    protected const NOW = 1800000000;

    protected MockCloud $cloud;

    protected FakeAdminSite $site;

    protected InMemoryOptionStore $options;

    protected function setUp(): void
    {
        $this->cloud = (new MockCloud(self::NOW))->withSiteKeys();
        $this->site = new FakeAdminSite();
        $this->options = new InMemoryOptionStore();
    }

    /**
     * Sends one admin request through a fresh adapter (one per request, as in WordPress).
     *
     * @param array<string, mixed>      $params
     * @param array<string, mixed>      $query
     * @param array<string, mixed>|null $body
     */
    protected function call(
        string $policy,
        string $method,
        string $template,
        array $params = [],
        array $query = [],
        ?array $body = null
    ): AdminAnswer {
        $answer = $this->proxy()->answer(new AdminCall($policy, $method, $template, $params, $query, $body));
        $json = (string) json_encode($answer->body);
        foreach (MockCloudAdmin::SECRETS as $secret) {
            self::assertStringNotContainsString($secret, $json, 'No cloud secret reaches the browser.');
        }

        return $answer;
    }

    protected function proxy(?CloudConnection $connection = null): CloudAdminProxy
    {
        $connection ??= new CloudConnection(
            MockCloud::CID,
            MockCloud::DASHBOARD,
            MockCloud::PUBLIC_API,
            new SiteKey(MockCloud::KEY_ID, Secret::of(MockCloud::KEY_SECRET)),
            Secret::of(MockCloud::WIDGET_SECRET)
        );
        $clients = new CloudClients(
            $this->cloud,
            new CloudSigner(static fn (): int => self::NOW, static fn (): string => 'https://site.example.test'),
            new CloudStatus($this->options),
            new CloudDevOverrides($this->options, static fn (): string => 'production'),
            static fn (): float => (float) self::NOW
        );

        return new CloudAdminProxy($clients->of($connection), $this->site);
    }

    /**
     * The decoded body of an answer, as the browser reads it.
     *
     * @return array<mixed>
     */
    protected static function json(AdminAnswer $answer): array
    {
        return (array) json_decode((string) json_encode($answer->body), true);
    }

    /**
     * The last request the mock cloud received: method, path, query and decoded body.
     *
     * @return array{method: string, path: string, query: array<mixed>, body: mixed}
     */
    protected function lastRequest(): array
    {
        return $this->request(count($this->cloud->requests) - 1);
    }

    /**
     * One request the mock cloud received, by its position.
     *
     * @return array{method: string, path: string, query: array<mixed>, body: mixed}
     */
    protected function request(int $index): array
    {
        $request = $this->cloud->requests[$index];
        parse_str((string) parse_url($request['url'], PHP_URL_QUERY), $query);

        return [
            'method' => $request['method'],
            'path' => (string) parse_url($request['url'], PHP_URL_PATH),
            'query' => $query,
            'body' => null === $request['body'] ? null : json_decode($request['body'], true),
        ];
    }
}
