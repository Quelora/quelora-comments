<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Cloud\Availability;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Cloud\Availability\CloudAvailability;
use Quelora\Comments\Cloud\Availability\CloudClosed;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteResponse;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryTransients;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * Quelora Cloud's availability switch (decision D165): what the file means, what a failure means, how long an answer
 * is kept, and that the request carries no site data.
 */
final class CloudAvailabilityTest extends TestCase
{
    private const NOW = 1800000000;

    private const OPEN = '{"schema":1,"cloud":{"available":true,'
        . '"signup_url":"https://comments.quelora.org/en/sign-up"}}';

    private const CLOSED = '{"schema":1,"cloud":{"available":false,'
        . '"signup_url":"https://comments.quelora.org/en/sign-up"}}';

    private InMemoryTransients $cache;

    protected function setUp(): void
    {
        $this->cache = new InMemoryTransients();
    }

    public function testAnOpenCloudIsAvailableWithItsSignUpPageAndKeptTwelveHours(): void
    {
        $http = RecordedRemoteHttp::body(self::OPEN);

        $answer = $this->availability($http)->check();

        self::assertSame(
            [
                'available' => true,
                'signUpUrl' => 'https://comments.quelora.org/en/sign-up',
                'checkedAt' => self::NOW,
                'failed' => false,
            ],
            $answer
        );
        self::assertSame(CloudAvailability::TTL, $this->cache->entries[CloudAvailability::TRANSIENT]['ttl']);
    }

    public function testAClosedCloudIsNotAvailableAndTheAnswerIsKeptTwelveHours(): void
    {
        $availability = $this->availability(RecordedRemoteHttp::body(self::CLOSED));

        self::assertFalse($availability->check()['available']);
        self::assertFalse($availability->check()['failed']);
        self::assertSame(CloudAvailability::TTL, $this->cache->entries[CloudAvailability::TRANSIENT]['ttl']);
        $this->expectException(CloudClosed::class);
        $availability->require();
    }

    public function testTheRequestIsAPlainGetWithThePluginsUserAgentWithoutAVersionAndAShortTimeout(): void
    {
        $http = RecordedRemoteHttp::body(self::OPEN);

        $this->availability($http)->check();

        self::assertCount(1, $http->requests);
        self::assertSame('https://comments.quelora.org/cloud.json', $http->requests[0]['url']);
        self::assertSame(
            ['Accept' => 'application/json', 'User-Agent' => 'Quelora-Comments'],
            $http->requests[0]['headers']
        );
        self::assertSame(3.0, $http->requests[0]['timeout']);
    }

    public function testTheKeptAnswerIsReadWithoutAsking(): void
    {
        $http = RecordedRemoteHttp::body(self::CLOSED);
        $availability = $this->availability($http);

        self::assertNull($availability->known(), 'Nothing is kept before anyone asked.');
        self::assertCount(0, $http->requests, 'Reading the kept answer asks nothing.');

        $asked = $availability->refresh();

        self::assertSame($asked, $availability->known());
        self::assertCount(1, $http->requests);
    }

    public function testAskingAgainReadsTheFileEvenWithAKeptAnswer(): void
    {
        $http = RecordedRemoteHttp::body(self::OPEN);
        $availability = $this->availability($http);

        $availability->refresh();
        $availability->refresh();

        self::assertCount(2, $http->requests, 'Each press of the button is a request.');
        self::assertTrue($availability->known()['available'] ?? false);
    }

    public function testAKeptAnswerIsUsedWithoutAskingAgain(): void
    {
        $http = RecordedRemoteHttp::body(self::OPEN);
        $availability = $this->availability($http);

        $availability->check();
        $availability->check();
        $availability->require();

        self::assertCount(1, $http->requests);
    }

    public function testATransportFailureIsNotAvailableAndKeptOneHour(): void
    {
        $availability = $this->availability(RecordedRemoteHttp::failing('cURL error 28: Operation timed out'));

        self::assertSame(
            ['available' => false, 'signUpUrl' => null, 'checkedAt' => self::NOW, 'failed' => true],
            $availability->check()
        );
        self::assertSame(CloudAvailability::FAILURE_TTL, $this->cache->entries[CloudAvailability::TRANSIENT]['ttl']);
    }

    /**
     * @return array<string, array{0: RemoteResponse}>
     */
    public static function failures(): array
    {
        return [
            'not found' => [new RemoteResponse(404, 'Not Found')],
            'server error' => [new RemoteResponse(502, 'error code: 502')],
            'a redirect' => [new RemoteResponse(301, '')],
            'an open file with another status' => [new RemoteResponse(203, self::OPEN)],
            'not JSON' => [new RemoteResponse(200, '<html>')],
            'empty' => [new RemoteResponse(200, '')],
            'another schema' => [new RemoteResponse(200, '{"schema":2,"cloud":{"available":true}}')],
            'a schema as text' => [new RemoteResponse(200, '{"schema":"1","cloud":{"available":true}}')],
            'no schema' => [new RemoteResponse(200, '{"cloud":{"available":true}}')],
            'no cloud' => [new RemoteResponse(200, '{"schema":1}')],
            'available as text' => [new RemoteResponse(200, '{"schema":1,"cloud":{"available":"true"}}')],
            'available as a number' => [new RemoteResponse(200, '{"schema":1,"cloud":{"available":1}}')],
            'too long' => [new RemoteResponse(200, '{"schema":1,"cloud":{"available":true},"x":"'
                . str_repeat('a', 70000) . '"}')],
        ];
    }

    /**
     * @dataProvider failures
     */
    public function testAnythingButAValidAnswerIsNotAvailableAndKeptOneHour(RemoteResponse $response): void
    {
        $availability = $this->availability(RecordedRemoteHttp::answers($response));

        $answer = $availability->check();

        self::assertFalse($answer['available']);
        self::assertTrue($answer['failed']);
        self::assertSame(CloudAvailability::FAILURE_TTL, $this->cache->entries[CloudAvailability::TRANSIENT]['ttl']);
    }

    public function testOtherMembersAreLeftForLaterAdditions(): void
    {
        $parsed = CloudAvailability::parse(
            '{"schema":1,"plans":[],"cloud":{"available":true,"regions":["eu"],'
            . '"terms_url":"https://evil.example/terms"}}'
        );

        self::assertSame(['available' => true, 'signUpUrl' => null], $parsed);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function links(): array
    {
        return [
            'the portal' => ['https://comments.quelora.org/en/sign-up', true],
            'quelora.org' => ['https://quelora.org/comments/sign-up', true],
            'http' => ['http://comments.quelora.org/en/sign-up', false],
            'another host' => ['https://evil.example/sign-up', false],
            'a lookalike host' => ['https://comments.quelora.org.evil.example/sign-up', false],
            'a host ending like it' => ['https://notquelora.org/sign-up', false],
            'a query' => ['https://comments.quelora.org/en/sign-up?ref=site', false],
            'a fragment' => ['https://comments.quelora.org/en/sign-up#plans', false],
            'credentials' => ['https://user@comments.quelora.org/en/sign-up', false],
            'a port' => ['https://comments.quelora.org:8443/en/sign-up', false],
            'javascript' => ['javascript:alert(1)', false],
        ];
    }

    /**
     * @dataProvider links
     */
    public function testOnlyAPlainQueloraAddressIsTakenAsTheSignUpPage(string $url, bool $taken): void
    {
        $body = (string) json_encode(['schema' => 1, 'cloud' => ['available' => true, 'signup_url' => $url]]);

        $parsed = CloudAvailability::parse($body);

        self::assertNotNull($parsed);
        self::assertSame($taken ? $url : null, $parsed['signUpUrl']);
        self::assertSame($taken, CloudAvailability::isQueloraLink($url));
    }

    public function testAKeptValueThisReleaseDidNotWriteIsAskedAgain(): void
    {
        $this->cache->set(CloudAvailability::TRANSIENT, ['available' => true], CloudAvailability::TTL);
        $http = RecordedRemoteHttp::body(self::CLOSED);

        self::assertFalse($this->availability($http)->check()['available']);
        self::assertCount(1, $http->requests);
    }

    private function availability(RecordedRemoteHttp $http): CloudAvailability
    {
        return new CloudAvailability($http, $this->cache, static fn (): int => self::NOW, 'Quelora-Comments');
    }
}
