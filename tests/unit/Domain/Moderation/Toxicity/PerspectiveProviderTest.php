<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation\Toxicity;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Domain\Moderation\Toxicity\PerspectiveProvider;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * The Perspective provider (specs/services.md §5.4) on recorded answers: the request it sends, the mapping of the
 * attributes, and a failure for each case the original answered with zeros.
 */
final class PerspectiveProviderTest extends TestCase
{
    private const KEY = 'test-perspective-key/+=';

    public function testTheRequestCarriesTheKeyTheTextAndTheSixAttributes(): void
    {
        $http = RecordedRemoteHttp::fixture('perspective-polite.json');

        (new PerspectiveProvider($http, 5.0))->scores('A perfectly friendly text', 'en', ['apiKey' => self::KEY]);

        $this->assertCount(1, $http->requests);
        $request = $http->requests[0];
        // Finding S-13: the key travels in the header, never in the URL.
        $this->assertSame(PerspectiveProvider::DEFAULT_URL, $request['url']);
        $this->assertSame(['x-goog-api-key' => self::KEY], $request['headers']);
        $this->assertSame(5.0, $request['timeout']);
        $this->assertSame(
            '{"comment":{"text":"A perfectly friendly text"},"languages":["en"],"requestedAttributes":{"TOXICITY":{},'
            . '"SEVERE_TOXICITY":{},"PROFANITY":{},"THREAT":{},"INSULT":{},"IDENTITY_ATTACK":{}},"doNotStore":true}',
            json_encode($request['body'])
        );
    }

    public function testTheConfigurationSetsTheUrlTheLanguagesAndDoNotStore(): void
    {
        $http = RecordedRemoteHttp::fixture('perspective-polite.json');
        $credentials = [
            'apiKey' => 'k',
            'url' => 'https://proxy.example.test/analyze?region=eu',
            'languages' => ['es', 'en'],
            'doNotStore' => false,
        ];

        (new PerspectiveProvider($http, 2.5))->scores('Hola', 'es', $credentials);

        $request = $http->requests[0];
        $this->assertSame('https://proxy.example.test/analyze?region=eu', $request['url']);
        $this->assertSame(['x-goog-api-key' => 'k'], $request['headers']);
        $this->assertSame(['es', 'en'], $request['body']['languages']);
        $this->assertFalse($request['body']['doNotStore']);
        $this->assertSame(2.5, $request['timeout']);
    }

    public function testAnEmptyLanguageListOrANonBooleanDoNotStoreFallsBack(): void
    {
        $http = RecordedRemoteHttp::fixture('perspective-polite.json');

        $credentials = ['apiKey' => 'k', 'languages' => [], 'doNotStore' => 'no'];

        (new PerspectiveProvider($http, 5.0))->scores('Hi', 'de', $credentials);

        $this->assertSame(['de'], $http->requests[0]['body']['languages']);
        $this->assertTrue($http->requests[0]['body']['doNotStore']);
    }

    public function testTheAttributesMapToTheNormalizedMetrics(): void
    {
        $scores = (new PerspectiveProvider(RecordedRemoteHttp::fixture('perspective-toxic.json'), 5.0))
            ->scores('Synthetic toxic text', 'en', ['apiKey' => 'k']);

        $this->assertSame(
            [
                'toxicity' => 0.9208099,
                'severe_toxicity' => 0.33762714,
                'obscene' => 0.12452364,
                'threat' => 0.051617846,
                'insult' => 0.88116777,
                'identity_attack' => 0.07152426,
            ],
            $scores
        );
    }

    public function testAMissingAttributeOrValueIsZero(): void
    {
        $scores = (new PerspectiveProvider(RecordedRemoteHttp::fixture('perspective-partial.json'), 5.0))
            ->scores('Some text', 'xx', ['apiKey' => 'k']);

        $this->assertSame(0.43570238, $scores['toxicity']);
        $this->assertSame(['severe_toxicity', 'obscene', 'threat', 'insult', 'identity_attack'], array_keys(
            array_filter($scores, static fn (float $score): bool => 0.0 === $score)
        ));
    }

    public function testWithoutAKeyNothingIsSent(): void
    {
        $http = RecordedRemoteHttp::fixture('perspective-polite.json');

        try {
            (new PerspectiveProvider($http, 5.0))->scores('Hi', 'en', ['apiKey' => '', 'url' => '']);
            $this->fail('No failure.');
        } catch (ModerationFailure $failure) {
            $this->assertSame('Perspective: no API key is set.', $failure->getMessage());
        }
        $this->assertSame([], $http->requests);
    }

    /**
     * @return iterable<string, array{RecordedRemoteHttp, string}>
     */
    public static function failures(): iterable
    {
        yield 'unsupported language' => [RecordedRemoteHttp::fixture('perspective-error-400.json', 400), 'HTTP 400'];
        yield 'refused key' => [RecordedRemoteHttp::fixture('perspective-error-403.json', 403), 'HTTP 403'];
        yield 'proxy page' => [RecordedRemoteHttp::fixture('proxy-error.html', 502), 'HTTP 502'];
        yield 'no attributeScores' => [RecordedRemoteHttp::fixture('perspective-malformed.json'), 'no attributeScores'];
        yield 'not JSON' => [RecordedRemoteHttp::fixture('proxy-error.html'), 'no attributeScores'];
        yield 'timeout' => [
            RecordedRemoteHttp::failing('http_request_failed: cURL error 28: Operation timed out after 5001 ms'),
            'cURL error 28',
        ];
    }

    /**
     * @dataProvider failures
     */
    public function testEveryCaseTheOriginalAnsweredWithZerosFails(RecordedRemoteHttp $http, string $reason): void
    {
        $this->expectException(ModerationFailure::class);
        $this->expectExceptionMessageMatches('/^Perspective: .*' . preg_quote($reason, '/') . '/');

        (new PerspectiveProvider($http, 5.0))->scores('Hi', 'en', ['apiKey' => self::KEY]);
    }

    public function testAFailureNeverNamesTheKey(): void
    {
        $echo = 'http_request_failed: could not reach https://x.test/?key=' . rawurlencode(self::KEY) . ' ' . self::KEY;

        try {
            (new PerspectiveProvider(RecordedRemoteHttp::failing($echo), 5.0))
                ->scores('Hi', 'en', ['apiKey' => self::KEY]);
            $this->fail('No failure.');
        } catch (ModerationFailure $failure) {
            $this->assertStringNotContainsString('test-perspective-key', $failure->getMessage());
            $this->assertStringContainsString('***', $failure->getMessage());
        }
    }
}
