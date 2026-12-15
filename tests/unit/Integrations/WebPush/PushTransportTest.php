<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\WebPush;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Identity\Base64Url;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteFailure;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteResponse;
use Quelora\Comments\Infrastructure\Jobs\RetryLater;
use Quelora\Comments\Integrations\WebPush\P256;
use Quelora\Comments\Integrations\WebPush\PayloadCipher;
use Quelora\Comments\Integrations\WebPush\PushEndpoint;
use Quelora\Comments\Integrations\WebPush\PushOutcome;
use Quelora\Comments\Integrations\WebPush\PushTransport;
use Quelora\Comments\Integrations\WebPush\VapidToken;
use RuntimeException;

/**
 * One push request: the encrypted body, the VAPID, TTL and Urgency headers, and what the push service's answer means
 * for the subscription.
 */
final class PushTransportTest extends TestCase
{
    private const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/abc';
    private const NOW = 1_800_000_000;

    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string, public: bool}> */
    private array $sent = [];

    /** @var list<RemoteResponse|string> */
    private array $answers = [];

    private string $uaPrivate;
    private string $uaPublic;
    private string $auth;

    protected function setUp(): void
    {
        [$this->uaPrivate, $this->uaPublic] = P256::generate();
        $this->auth = random_bytes(16);
    }

    public function testTheRequestCarriesTheEncryptedMessageAndTheHeaders(): void
    {
        $this->answers = [new RemoteResponse(201, '')];
        [$private, $public] = P256::generate();

        $outcome = $this->transport()->send(
            self::ENDPOINT,
            Base64Url::encode($this->uaPublic),
            base64_encode($this->auth),
            '{"title":"Hi"}',
            new VapidToken($private, $public, 'mailto:admin@example.org')
        );

        $this->assertSame(PushOutcome::SENT, $outcome->kind);
        $this->assertCount(1, $this->sent);
        $request = $this->sent[0];
        $this->assertSame('POST', $request['method']);
        $this->assertSame(self::ENDPOINT, $request['url']);
        $this->assertTrue($request['public']);
        $this->assertSame('aes128gcm', $request['headers']['Content-Encoding']);
        $this->assertSame('application/octet-stream', $request['headers']['Content-Type']);
        $this->assertSame('86400', $request['headers']['TTL']);
        $this->assertSame('normal', $request['headers']['Urgency']);
        $this->assertStringStartsWith('vapid t=', $request['headers']['Authorization']);
        $this->assertStringEndsWith(', k=' . Base64Url::encode($public), $request['headers']['Authorization']);
        $this->assertSame(
            '{"title":"Hi"}',
            WebPushVectors::decrypt((string) $request['body'], $this->uaPrivate, $this->uaPublic, $this->auth)
        );
    }

    /**
     * @return array<string, array{RemoteResponse|string, string, ?int}>
     */
    public static function answers(): array
    {
        return [
            'ok 200' => [new RemoteResponse(200, ''), PushOutcome::SENT, null],
            'created 201' => [new RemoteResponse(201, ''), PushOutcome::SENT, null],
            '404 gone' => [new RemoteResponse(404, ''), PushOutcome::GONE, null],
            '410 gone' => [new RemoteResponse(410, ''), PushOutcome::GONE, null],
            '429 with seconds' => [new RemoteResponse(429, '', ['retry-after' => '120']), PushOutcome::RETRY, 120_000],
            '503 with a date' => [
                new RemoteResponse(503, '', ['retry-after' => gmdate('D, d M Y H:i:s \G\M\T', self::NOW + 30)]),
                PushOutcome::RETRY,
                30_000,
            ],
            '500 without a delay' => [new RemoteResponse(500, ''), PushOutcome::RETRY, null],
            '429 asking too long' => [
                new RemoteResponse(429, '', ['retry-after' => '999999999']),
                PushOutcome::RETRY,
                RetryLater::MAX_MS,
            ],
            '400 refused' => [new RemoteResponse(400, ''), PushOutcome::FAILED, null],
            '403 bad VAPID' => [new RemoteResponse(403, ''), PushOutcome::FAILED, null],
            '413 too large' => [new RemoteResponse(413, ''), PushOutcome::FAILED, null],
            'no answer' => ['timed out', PushOutcome::RETRY, null],
        ];
    }

    /**
     * @dataProvider answers
     */
    public function testTheAnswerDecidesTheOutcome(
        RemoteResponse|string $answer,
        string $kind,
        ?int $retryAfterMs
    ): void {
        $this->answers = [$answer];

        $outcome = $this->send(self::ENDPOINT);

        $this->assertSame($kind, $outcome->kind);
        $this->assertSame($retryAfterMs, $outcome->retryAfterMs);
    }

    public function testAnEndpointTheSiteMustNotCallIsGoneWithoutARequest(): void
    {
        $this->answers = [new RemoteResponse(201, '')];

        $this->assertSame(PushOutcome::GONE, $this->send('https://127.0.0.1/push')->kind);
        $this->assertSame(PushOutcome::GONE, $this->send('https://blog.example.org/push')->kind);
        $this->assertSame([], $this->sent);
    }

    public function testStoredKeysThatAreNoLongerValidAreGoneWithoutARequest(): void
    {
        $this->answers = [new RemoteResponse(201, '')];
        [$private, $public] = P256::generate();

        $outcome = $this->transport()->send(
            self::ENDPOINT,
            Base64Url::encode(substr($this->uaPublic, 0, 40)),
            Base64Url::encode($this->auth),
            '{}',
            new VapidToken($private, $public, 'mailto:admin@example.org')
        );

        $this->assertSame(PushOutcome::GONE, $outcome->kind);
        $this->assertSame([], $this->sent);
    }

    private function send(string $endpoint): PushOutcome
    {
        [$private, $public] = P256::generate();

        return $this->transport()->send(
            $endpoint,
            Base64Url::encode($this->uaPublic),
            Base64Url::encode($this->auth),
            '{}',
            new VapidToken($private, $public, 'mailto:admin@example.org')
        );
    }

    private function transport(): PushTransport
    {
        $test = $this;
        $http = new class ($test) implements RemoteHttp {
            public function __construct(private PushTransportTest $test)
            {
            }

            public function postJson(string $url, array $headers, array $body, float $timeout): RemoteResponse
            {
                throw new RuntimeException('Not used.');
            }

            public function postForm(string $url, array $fields, float $timeout): RemoteResponse
            {
                throw new RuntimeException('Not used.');
            }

            public function get(string $url, array $headers, float $timeout): RemoteResponse
            {
                throw new RuntimeException('Not used.');
            }

            public function request(
                string $method,
                string $url,
                array $headers,
                ?string $body,
                float $timeout,
                bool $publicOnly
            ): RemoteResponse {
                return $this->test->record($method, $url, $headers, $body, $publicOnly);
            }
        };

        return new PushTransport(
            $http,
            new PayloadCipher(),
            new PushEndpoint('blog.example.org'),
            static fn (): int => self::NOW
        );
    }

    /**
     * Records a request and answers the next answer.
     *
     * @param array<string, string> $headers
     * @throws RemoteFailure For an answer that is a transport failure.
     */
    public function record(string $method, string $url, array $headers, ?string $body, bool $public): RemoteResponse
    {
        $this->sent[] = [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body' => $body,
            'public' => $public,
        ];
        $answer = $this->answers[min(count($this->sent), count($this->answers)) - 1];
        if (is_string($answer)) {
            throw new RemoteFailure($answer);
        }

        return $answer;
    }
}
