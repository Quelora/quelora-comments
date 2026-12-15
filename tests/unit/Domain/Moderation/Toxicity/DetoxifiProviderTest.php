<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation\Toxicity;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Domain\Moderation\Toxicity\DetoxifiProvider;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * The Detoxifi provider (specs/services.md §5.5) on recorded answers: the request, the `parseFloat(x) || 0.0`
 * reading of the flat answer, and the failures.
 */
final class DetoxifiProviderTest extends TestCase
{
    public function testTheRequestCarriesTheTextTheLanguageAndTheKeyAsBearer(): void
    {
        $http = RecordedRemoteHttp::fixture('detoxifi-polite.json');

        $scores = (new DetoxifiProvider($http, 5.0))->scores(
            'Un texto amable',
            'es',
            ['apiKey' => 'test-detoxifi-key', 'url' => 'http://detoxify.internal.test:8000/moderate']
        );

        $this->assertSame(
            [[
                'url' => 'http://detoxify.internal.test:8000/moderate',
                'headers' => ['Authorization' => 'Bearer test-detoxifi-key'],
                'body' => ['text' => 'Un texto amable', 'language' => 'es'],
                'timeout' => 5.0,
            ]],
            $http->requests
        );
        $this->assertSame(
            [
                'toxicity' => 0.000734,
                'severe_toxicity' => 0.000112,
                'obscene' => 0.000181,
                'threat' => 0.000119,
                'insult' => 0.000171,
                'identity_attack' => 0.000137,
            ],
            $scores
        );
    }

    public function testWithoutKeyOrUrlTheDefaultEndpointIsCalledWithoutAuthorization(): void
    {
        $http = RecordedRemoteHttp::fixture('detoxifi-toxic.json');

        $scores = (new DetoxifiProvider($http, 5.0))->scores('Text', 'en', ['apiKey' => null, 'url' => '']);

        $this->assertSame(DetoxifiProvider::DEFAULT_URL, $http->requests[0]['url']);
        $this->assertSame([], $http->requests[0]['headers']);
        $this->assertSame(0.974512, $scores['toxicity']);
    }

    public function testValuesAreReadAsNumbersWithinZeroAndOne(): void
    {
        $scores = (new DetoxifiProvider(RecordedRemoteHttp::fixture('detoxifi-loose.json'), 5.0))
            ->scores('Text', 'en', ['url' => 'http://detoxify.internal.test/moderate']);

        $this->assertSame(
            [
                'toxicity' => 0.65,
                'severe_toxicity' => 0.0,
                'obscene' => 0.0,
                'threat' => 0.0,
                'insult' => 1.0,
                'identity_attack' => 0.0,
            ],
            $scores
        );
    }

    /**
     * @return iterable<string, array{RecordedRemoteHttp, string}>
     */
    public static function failures(): iterable
    {
        yield 'model not ready' => [RecordedRemoteHttp::fixture('detoxifi-error-503.json', 503), 'HTTP 503'];
        yield 'proxy page' => [RecordedRemoteHttp::fixture('proxy-error.html', 502), 'HTTP 502'];
        yield 'not JSON' => [RecordedRemoteHttp::fixture('proxy-error.html'), 'not a JSON object'];
        yield 'a list' => [RecordedRemoteHttp::fixture('detoxifi-list.json'), 'not a JSON object'];
        yield 'refused' => [
            RecordedRemoteHttp::failing('http_request_failed: cURL error 7: Failed to connect to localhost port 8000'),
            'cURL error 7',
        ];
        yield 'timeout' => [
            RecordedRemoteHttp::failing('http_request_failed: cURL error 28: Operation timed out after 5000 ms'),
            'cURL error 28',
        ];
    }

    /**
     * @dataProvider failures
     */
    public function testEveryCaseTheOriginalAnsweredWithZerosFails(RecordedRemoteHttp $http, string $reason): void
    {
        $this->expectException(ModerationFailure::class);
        $this->expectExceptionMessageMatches('/^Detoxifi: .*' . preg_quote($reason, '/') . '/');

        (new DetoxifiProvider($http, 5.0))->scores('Text', 'en', ['apiKey' => 'test-detoxifi-key']);
    }

    public function testAFailureNeverNamesTheKey(): void
    {
        $http = RecordedRemoteHttp::failing('http_request_failed: rejected Bearer test-detoxifi-key');

        try {
            (new DetoxifiProvider($http, 5.0))->scores('Text', 'en', ['apiKey' => 'test-detoxifi-key']);
            $this->fail('No failure.');
        } catch (ModerationFailure $failure) {
            $this->assertSame('Detoxifi: http_request_failed: rejected Bearer ***', $failure->getMessage());
        }
    }
}
