<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation\Toxicity;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Domain\Moderation\Toxicity\SiteToxicityScorer;
use Quelora\Comments\Domain\Moderation\Toxicity\ToxicityProviders;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * The comment pipeline's toxicity check (specs/services.md §5.1, §5.6, decision D25) with the real providers on
 * recorded answers: the gate, the thresholds, fail open on a provider failure, fail closed on an unknown provider.
 */
final class SiteToxicityScorerTest extends TestCase
{
    private const KEY = 'test-detoxifi-key';

    /** @var list<string> */
    private array $log = [];

    public function testAScoreBelowEveryThresholdPassesWithItsScores(): void
    {
        $verdict = $this->scorer(RecordedRemoteHttp::fixture('detoxifi-polite.json'), $this->detoxifi())
            ->score('A perfectly friendly text', 'en');

        $this->assertTrue($verdict->polite);
        $this->assertSame(0.000734, $verdict->scores['toxicity'] ?? null);
        $this->assertCount(6, (array) $verdict->scores);
    }

    public function testAScoreAtOrAboveItsThresholdIsRefusedWithItsScores(): void
    {
        $http = RecordedRemoteHttp::fixture('detoxifi-toxic.json');

        $default = $this->scorer($http, $this->detoxifi())->score('Synthetic toxic text', 'en');
        $lenient = $this->scorer($http, $this->detoxifi(['thresholds' => ['toxicity' => 0.99, 'insult' => 0.9]]))
            ->score('Synthetic toxic text', 'en');
        $exact = $this->scorer(
            $http,
            $this->detoxifi(['thresholds' => ['toxicity' => 0.99, 'insult' => 0.861344]])
        )->score('Synthetic toxic text', 'en');

        $this->assertFalse($default->polite, 'toxicity 0.97 reaches the default 0.8.');
        $this->assertSame(0.974512, $default->scores['toxicity'] ?? null);
        $this->assertTrue($lenient->polite, 'No score reaches its own threshold.');
        $this->assertFalse($exact->polite, 'The comparison is inclusive.');
    }

    public function testDetoxifiScoresWithItsOwnDetails(): void
    {
        $http = RecordedRemoteHttp::fixture('detoxifi-toxic.json');
        $config = [
            'enabled' => true,
            'provider' => 'Detoxifi',
            'thresholds' => ['toxicity' => 0.99, 'obscene' => 0.99, 'insult' => 0.99],
            'providerDetails' => ['Detoxifi' => ['apiKey' => '', 'url' => 'http://detoxify.internal.test/moderate']],
        ];

        $verdict = $this->scorer($http, $config)->score('Texto', 'es');

        $this->assertTrue($verdict->polite);
        $this->assertSame(0.974512, $verdict->scores['toxicity'] ?? null);
        $this->assertSame('http://detoxify.internal.test/moderate', $http->requests[0]['url']);
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function unscoredConfigurations(): iterable
    {
        yield 'off' => [['enabled' => false, 'providerDetails' => ['Detoxifi' => ['apiKey' => self::KEY]]]];
        yield 'on without key or URL' => [[
            'enabled' => true,
            'provider' => 'Detoxifi',
            'providerDetails' => [
                'Detoxifi' => ['apiKey' => '', 'url' => ''],
                'Another' => ['url' => 'http://x.test'],
            ],
        ]];
        yield 'Perspective, whose service ended' => [[
            'enabled' => true,
            'provider' => 'Perspective',
            'providerDetails' => ['Perspective' => ['apiKey' => self::KEY, 'url' => '']],
        ]];
        yield 'no configuration' => [[]];
    }

    /**
     * @dataProvider unscoredConfigurations
     * @param array<mixed> $config
     */
    public function testWithoutAProviderToAskTheTextPassesUnscored(array $config): void
    {
        $http = RecordedRemoteHttp::fixture('detoxifi-toxic.json');

        $verdict = $this->scorer($http, $config)->score('Synthetic toxic text', 'en');

        $this->assertTrue($verdict->polite);
        $this->assertNull($verdict->scores);
        $this->assertSame([], $http->requests);
    }

    public function testTheLegacyFlatKeyStillScores(): void
    {
        $http = RecordedRemoteHttp::fixture('detoxifi-toxic.json');
        $config = [
            'enabled' => true,
            'provider' => 'Detoxifi',
            'apiKey' => 'legacy-key',
            'threshold' => 0.99,
            'providerDetails' => ['Detoxifi' => ['apiKey' => '', 'url' => '']],
        ];

        $verdict = $this->scorer($http, $config)->score('Synthetic toxic text', 'en');

        $this->assertTrue($verdict->polite, 'The legacy threshold applies to every metric.');
        $this->assertSame(['Authorization' => 'Bearer legacy-key'], $http->requests[0]['headers']);
    }

    /**
     * @return iterable<string, array{RecordedRemoteHttp}>
     */
    public static function providerFailures(): iterable
    {
        yield 'timeout' => [RecordedRemoteHttp::failing('http_request_failed: cURL error 28: Operation timed out')];
        yield 'HTTP error' => [RecordedRemoteHttp::fixture('detoxifi-error-503.json', 503)];
        yield 'malformed answer' => [RecordedRemoteHttp::fixture('detoxifi-list.json')];
    }

    /**
     * @dataProvider providerFailures
     */
    public function testAProviderFailureAcceptsTheTextUnscoredAndIsLogged(RecordedRemoteHttp $http): void
    {
        $verdict = $this->scorer($http, $this->detoxifi())->score('Private words of an author', 'en');

        $this->assertTrue($verdict->polite, 'Fail open, as the original.');
        $this->assertNull($verdict->scores);
        $this->assertCount(1, $this->log);
        $this->assertStringStartsWith(
            'Quelora Comments: toxicity scoring failed, comment accepted unscored. Detoxifi: ',
            $this->log[0]
        );
        $this->assertStringNotContainsString(self::KEY, $this->log[0]);
        $this->assertStringNotContainsString('Private words', $this->log[0]);
    }

    public function testAnUnknownProviderRefusesTheText(): void
    {
        $http = RecordedRemoteHttp::fixture('detoxifi-polite.json');

        $this->expectException(ModerationFailure::class);

        $this->scorer($http, ['enabled' => true, 'provider' => 'Confluence', 'apiKey' => 'k'])->score('Hi', 'en');
    }

    /**
     * An enabled Detoxifi configuration with a key, as the settings screen saves it.
     *
     * @param array<mixed> $overrides
     * @return array<mixed>
     */
    private function detoxifi(array $overrides = []): array
    {
        return $overrides + [
            'enabled' => true,
            'provider' => 'Detoxifi',
            'thresholds' => array_fill_keys(
                ['toxicity', 'severe_toxicity', 'obscene', 'threat', 'insult', 'identity_attack'],
                0.8
            ),
            'providerDetails' => [
                'Detoxifi' => ['apiKey' => self::KEY, 'url' => ''],
            ],
        ];
    }

    /**
     * @param array<mixed> $config
     */
    private function scorer(RecordedRemoteHttp $http, array $config): SiteToxicityScorer
    {
        return new SiteToxicityScorer(
            ToxicityProviders::analysis($http, 5),
            static fn (): array => $config,
            function (string $line): void {
                $this->log[] = $line;
            }
        );
    }
}
