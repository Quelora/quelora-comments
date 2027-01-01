<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Domain\Moderation\Toxicity\ToxicityAnalysis;
use Quelora\Comments\Domain\Moderation\Toxicity\ToxicityProvider;
use Quelora\Comments\Tests\Unit\Doubles\RecordingToxicityProvider;

/**
 * Covers `toxicityService.analyze` (specs/services.md §5.3): provider choice, credentials, thresholds and the
 * answers without scores.
 */
final class ToxicityAnalysisTest extends TestCase
{
    private const LOW = [
        'toxicity' => 0.1,
        'severe_toxicity' => 0.0,
        'obscene' => 0.0,
        'threat' => 0.0,
        'insult' => 0.2,
        'identity_attack' => 0.0,
    ];

    public function testWithoutConfigurationThereAreNoScores(): void
    {
        $analysis = new ToxicityAnalysis(['detoxifi' => new RecordingToxicityProvider(self::LOW)]);
        $result = $analysis->analyze('Hi', 'en', []);

        $this->assertNull($result->isPolite);
        $this->assertNull($result->scores);
    }

    public function testADisabledConfigurationIsPoliteWithEmptyScores(): void
    {
        $result = (new ToxicityAnalysis())->analyze('Hi', 'en', ['enabled' => false]);

        $this->assertTrue($result->isPolite);
        $this->assertSame([], $result->scores);
    }

    public function testAnUnknownProviderOrOneWithoutImplementationGivesNoScores(): void
    {
        $analysis = new ToxicityAnalysis(['detoxifi' => new RecordingToxicityProvider(self::LOW)]);
        $empty = new ToxicityAnalysis();

        $this->assertNull($analysis->analyze('Hi', 'en', ['enabled' => true, 'provider' => 'Other'])->scores);
        $this->assertNull($analysis->analyze('Hi', 'en', ['enabled' => true, 'provider' => 'Perspective'])->scores);
        $this->assertNull($empty->analyze('Hi', 'en', ['enabled' => true, 'provider' => 'Detoxifi'])->scores);
    }

    public function testAFailingProviderGivesNoScores(): void
    {
        $failing = new class implements ToxicityProvider {
            public function scores(string $text, string $language, array $credentials): array
            {
                throw new ModerationFailure('Timeout.');
            }
        };

        $result = (new ToxicityAnalysis(['detoxifi' => $failing]))->analyze('Hi', 'en', ['enabled' => true]);

        $this->assertNull($result->isPolite);
        $this->assertNull($result->scores);
        $this->assertTrue($result->providerFailure());
        $this->assertSame('Timeout.', $result->failure);
    }

    public function testAnEmptyEntryOfTheProviderLeavesTheLegacyFields(): void
    {
        // The settings' defaults add an empty entry per provider; a legacy configuration keeps its flat key.
        $provider = new RecordingToxicityProvider(self::LOW);
        $config = [
            'enabled' => true,
            'apiKey' => 'legacy-key',
            'providerDetails' => ['Detoxifi' => ['apiKey' => '', 'url' => '']],
        ];

        (new ToxicityAnalysis(['detoxifi' => $provider]))->analyze('Hi', 'en', $config);

        $this->assertSame('legacy-key', $provider->calls[0][2]['apiKey']);
    }

    public function testThePipelineScoresOnlyAnEnabledConfigurationWithAKeyOrAUrl(): void
    {
        $details = static fn (string $key, string $url): array => [
            'enabled' => true,
            'provider' => 'Detoxifi',
            'providerDetails' => ['Detoxifi' => ['apiKey' => $key, 'url' => $url]],
        ];

        $this->assertTrue(ToxicityAnalysis::runs($details('k', '')));
        $this->assertTrue(ToxicityAnalysis::runs($details('', 'http://x.test')));
        $this->assertFalse(ToxicityAnalysis::runs($details('', '')));
        $this->assertFalse(ToxicityAnalysis::runs(['enabled' => false] + $details('k', '')));
        $this->assertFalse(ToxicityAnalysis::runs(['enabled' => 'yes'] + $details('k', '')));
        $this->assertTrue(ToxicityAnalysis::runs(['enabled' => true, 'apiKey' => 'legacy-key']));
        $this->assertFalse(ToxicityAnalysis::runs([]));
    }

    public function testAConfigurationThatStillNamesPerspectiveScoresNothing(): void
    {
        // Google ended the service on 2026-12-31: the comment passes as with the scoring off, and nothing is sent.
        foreach (['Perspective', 'perspective'] as $name) {
            $this->assertFalse(ToxicityAnalysis::runs([
                'enabled' => true,
                'provider' => $name,
                'apiKey' => 'legacy-key',
                'providerDetails' => ['Perspective' => ['apiKey' => 'own-key', 'url' => 'https://x.test']],
            ]));
        }
    }

    public function testTheProviderGetsItsOwnDetailsMatchedWithoutCase(): void
    {
        $provider = new RecordingToxicityProvider(self::LOW);
        $config = [
            'enabled' => true,
            'provider' => 'detoxifi',
            'apiKey' => 'legacy-key',
            'providerDetails' => ['Detoxifi' => ['apiKey' => 'own-key', 'url' => '']],
        ];

        $result = (new ToxicityAnalysis(['detoxifi' => $provider]))->analyze('Hola', 'es', $config);

        $this->assertTrue($result->isPolite);
        $this->assertSame(self::LOW, $result->scores);
        $this->assertSame([['Hola', 'es', ['apiKey' => 'own-key', 'url' => '']]], $provider->calls);
    }

    public function testWithoutDetailsTheLegacyFieldsAreTheCredentials(): void
    {
        $provider = new RecordingToxicityProvider(self::LOW);
        $config = [
            'enabled' => true,
            'provider' => 'Detoxifi',
            'apiKey' => 'legacy-key',
            'url' => 'http://localhost:8000/moderate',
            'configJson' => ['languages' => ['es'], 'doNotStore' => true],
        ];

        (new ToxicityAnalysis(['detoxifi' => $provider]))->analyze('Hola', 'es', $config);

        $this->assertSame(
            [
                'apiKey' => 'legacy-key',
                'url' => 'http://localhost:8000/moderate',
                'languages' => ['es'],
                'doNotStore' => true,
            ],
            $provider->calls[0][2]
        );
    }

    public function testAScoreAtItsThresholdIsNotPolite(): void
    {
        $provider = new RecordingToxicityProvider(['toxicity' => 0.5] + self::LOW);
        $analysis = new ToxicityAnalysis(['detoxifi' => $provider]);

        $strict = $analysis->analyze('x', 'en', ['enabled' => true, 'thresholds' => ['toxicity' => 0.5]]);
        $loose = $analysis->analyze('x', 'en', ['enabled' => true, 'thresholds' => ['toxicity' => 0.6]]);
        $legacy = $analysis->analyze('x', 'en', ['enabled' => true, 'threshold' => 0.5]);
        $default = $analysis->analyze('x', 'en', ['enabled' => true, 'thresholds' => ['insult' => 0.9]]);

        $this->assertFalse($strict->isPolite, 'Inclusive comparison.');
        $this->assertTrue($loose->isPolite);
        $this->assertFalse($legacy->isPolite, 'The legacy threshold applies to every metric.');
        $this->assertTrue($default->isPolite, 'A metric without threshold uses 0.8.');
    }
}
