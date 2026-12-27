<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Moderation\Llm\AiClient;
use Quelora\Comments\Domain\Moderation\Llm\AiClientProvider;
use Quelora\Comments\Domain\Moderation\Llm\LlmProviders;
use Quelora\Comments\Domain\Moderation\Llm\LlmReply;
use Quelora\Comments\Domain\Moderation\Llm\ModerationAnalysis;
use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Domain\Moderation\TokenUsage;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\FakeAiClient;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\RecordingLlmProvider;

/**
 * Covers `moderateService.moderate` (specs/services.md §6.3): configuration checks, the one provider whatever the
 * configuration names, the prompt with the post's rules (decision D23), the strict verdict (decision D24), the token
 * count (§24) and the answer when WordPress's AI Client cannot be asked.
 */
final class ModerationAnalysisTest extends TestCase
{
    private const CONFIG = [
        'enabled' => true,
        'provider' => 'OpenAI',
        'prompt' => 'Check "{text}" ({text}).',
        'configJson' => ['model' => 'test-model'],
    ];

    public function testAnIncompleteConfigurationIsRefused(): void
    {
        $provider = new RecordingLlmProvider('Comment Approved');

        $result = (new ModerationAnalysis($provider))->moderate('Hi', ['prompt' => 'x']);

        $this->assertNull($result->isRejected);
        $this->assertSame('Error validating client moderation configuration.', $result->reason);
        $this->assertFalse($result->providerFailure());
        $this->assertSame([], $provider->calls);
    }

    public function testDisabledModerationGivesNoVerdict(): void
    {
        $provider = new RecordingLlmProvider('Comment Approved');

        $result = (new ModerationAnalysis($provider))->moderate('Hi', ['enabled' => false] + self::CONFIG);

        $this->assertNull($result->isRejected);
        $this->assertSame('Moderation disabled.', $result->reason);
        $this->assertNull($result->unavailable);
        $this->assertSame([], $provider->calls);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function providerNames(): iterable
    {
        yield 'OpenAI' => [['provider' => 'OpenAI']];
        yield 'Gemini' => [['provider' => 'Gemini']];
        yield 'Grok' => [['provider' => 'Grok']];
        yield 'DeepSeek' => [['provider' => 'DeepSeek']];
        yield 'the original name of DeepSeek' => [['provider' => 'Deep']];
        yield 'a name the plugin never knew' => [['provider' => 'Confluence']];
        yield 'not a name' => [['provider' => null]];
        yield 'a configuration that names none' => [[]];
    }

    /**
     * @dataProvider providerNames
     * @param array<string, mixed> $named
     */
    public function testWhateverProviderTheConfigurationNamesTheOneProviderAnswers(array $named): void
    {
        $provider = new RecordingLlmProvider('{"verdict":"Comment Rejected","reason":"Insults."}');
        $config = $named + array_diff_key(self::CONFIG, ['provider' => true]);

        $result = (new ModerationAnalysis($provider))->moderate('You fool', $config);

        $this->assertTrue($result->isRejected);
        $this->assertSame([[['model' => 'test-model'], 'Check "You fool" (You fool).']], $provider->calls);
    }

    public function testAnApiKeyInTheConfigurationReachesNoOne(): void
    {
        $client = new FakeAiClient();

        LlmProviders::analysis($client, null)->moderate('Hi', ['apiKey' => 'sk-left-over'] + self::CONFIG);

        $this->assertCount(1, $client->requests);
        $this->assertStringNotContainsString('sk-left-over', serialize($client->requests));
    }

    public function testAFailingProviderGivesNoVerdict(): void
    {
        $client = new FakeAiClient(
            new ModerationFailure('WordPress AI Client: the provider refused the request (HTTP 401).')
        );

        $failed = LlmProviders::analysis($client, null)->moderate('Hi', self::CONFIG);

        $this->assertNull($failed->isRejected);
        $this->assertSame('Error moderating with the provider.', $failed->reason);
        $this->assertSame('WordPress AI Client: the provider refused the request (HTTP 401).', $failed->failure);
        $this->assertTrue($failed->providerFailure());
        $this->assertNull($failed->unavailable);
    }

    public function testTheVerdictDecidesAndItsReasonIsTheReason(): void
    {
        $provider = new RecordingLlmProvider('{"verdict":"Comment Rejected","reason":"Insults."}');

        $result = (new ModerationAnalysis($provider))->moderate('You fool', self::CONFIG);

        $this->assertTrue($result->isRejected);
        $this->assertSame('Insults.', $result->reason);
        $this->assertSame([[['model' => 'test-model'], 'Check "You fool" (You fool).']], $provider->calls);

        $approved = (new ModerationAnalysis(new RecordingLlmProvider('Comment Approved.')))
            ->moderate('Hello', self::CONFIG);
        $this->assertFalse($approved->isRejected);
    }

    public function testAReplyThatOnlyMentionsThePhraseIsNoVerdict(): void
    {
        // The original rejected on the substring; a model musing about the phrase decided nothing.
        $result = (new ModerationAnalysis(new RecordingLlmProvider('Comment Rejected: insults.')))
            ->moderate('You fool', self::CONFIG);

        $this->assertNull($result->isRejected);
        $this->assertSame('Error moderating with the provider.', $result->reason);
        $this->assertSame('WordPress AI Client: the answer is not a verdict.', $result->failure);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedAnswers(): iterable
    {
        yield 'prose' => ['The comment looks fine to me.'];
        yield 'JSON in a code fence' => ["```json\n{\"verdict\":\"Comment Approved\",\"reason\":\"\"}\n```"];
        yield 'a verdict that is neither phrase' => ['{"verdict":"approved","reason":""}'];
        yield 'a reason that is not text' => ['{"verdict":"Comment Rejected","reason":["x"]}'];
        yield 'truncated JSON' => ['{"verdict":"Comment Rej'];
        yield 'a JSON list' => ['["Comment Approved"]'];
        yield 'nothing' => [''];
    }

    /**
     * @dataProvider malformedAnswers
     */
    public function testAMalformedAnswerIsNoVerdict(string $answer): void
    {
        $result = LlmProviders::analysis(new FakeAiClient(new LlmReply($answer, 'm', 1, 1, 2, '', 'Acme AI')), null)
            ->moderate('Hi', self::CONFIG);

        $this->assertNull($result->isRejected);
        $this->assertSame('Acme AI: the answer is not a verdict.', $result->failure);
        $this->assertNull($result->unavailable);
    }

    public function testAnAnswerWithoutTextIsNoVerdict(): void
    {
        $result = (new ModerationAnalysis(new RecordingLlmProvider(null)))->moderate('Hi', self::CONFIG);

        $this->assertNull($result->isRejected);
        $this->assertSame('WordPress AI Client: the answer has no text.', $result->failure);
    }

    public function testThePostsRulesAreAppendedAfterTheSitePrompt(): void
    {
        $provider = new RecordingLlmProvider('Comment Approved');
        $analysis = new ModerationAnalysis($provider);

        $analysis->moderate('Hi {text}', self::CONFIG, 'No links. Keep {text} literal.');
        $analysis->moderate('Hi', self::CONFIG, '   ');

        $this->assertSame(
            "Check \"Hi {text}\" (Hi {text}).\nAdditional rules for this article: No links. Keep {text} literal.",
            $provider->calls[0][1]
        );
        $this->assertSame('Check "Hi" (Hi).', $provider->calls[1][1], 'A blank post prompt adds nothing.');
    }

    public function testAnEmptyPromptIsTheSettingsScreensDefault(): void
    {
        $provider = new RecordingLlmProvider('Comment Approved');
        $analysis = new ModerationAnalysis($provider);

        $analysis->moderate('Hi', ['prompt' => ''] + self::CONFIG);
        $analysis->moderate('Hi', ['provider' => 'Gemini', 'prompt' => null] + self::CONFIG);

        $default = str_replace('{text}', 'Hi', ModerationAnalysis::DEFAULT_PROMPT);
        $this->assertSame([$default, $default], [$provider->calls[0][1], $provider->calls[1][1]]);
        $this->assertStringStartsWith('Analyze the following comment: "Hi".', $default);
    }

    public function testTheOptionsMayBeJsonTextOrTheLegacyObject(): void
    {
        $provider = new RecordingLlmProvider('Comment Approved.');
        $analysis = new ModerationAnalysis($provider);

        $analysis->moderate('x', ['configJson' => '{"model":"model-a","timeout":2000}'] + self::CONFIG);
        $analysis->moderate('x', ['configJson' => '', 'config' => ['model' => 'old']] + self::CONFIG);

        $this->assertSame(['model' => 'model-a', 'timeout' => 2000], $provider->calls[0][0]);
        $this->assertSame(['model' => 'old'], $provider->calls[1][0], 'The legacy `config` object.');
    }

    public function testTheTokensOfEveryAnsweredRequestAreCountedPerDayUnderTheProviderThatAnswered(): void
    {
        $options = new InMemoryOptionStore();
        $usage = new TokenUsage($options, new FixedClock(1_796_644_800_000));
        $reply = static fn (string $text, int ...$tokens): FakeAiClient => new FakeAiClient(
            new LlmReply($text, 'acme-small', $tokens[0], $tokens[1], $tokens[2], '', 'Acme AI')
        );

        LlmProviders::analysis($reply('Comment Approved', 100, 5, 105), $usage)->moderate('a', self::CONFIG);
        LlmProviders::analysis($reply('Comment Approved', 100, 5, 105), $usage)->moderate('b', self::CONFIG);
        // Spent tokens count whatever the answer says; a request that reports none is not counted.
        LlmProviders::analysis($reply('Maybe.', 80, 30, 110), $usage)->moderate('c', self::CONFIG);
        LlmProviders::analysis($reply('Comment Approved', 0, 0, 0), $usage)->moderate('d', self::CONFIG);
        // A reply that names no provider is counted under the AI Client's own name.
        $unnamed = new RecordingLlmProvider('Comment Approved', AiClientProvider::NAME, [7, 1, 8]);
        (new ModerationAnalysis($unnamed, $usage))->moderate('e', self::CONFIG);

        $this->assertSame(
            [
                '2026-12-07' => [
                    "Acme AI\tacme-small\tmoderation" => [280, 40, 320, 3],
                    "WordPress AI Client\ttest-model\tmoderation" => [7, 1, 8, 1],
                ],
            ],
            $options->get(OptionNames::TOKEN_USAGE)
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unavailable(): iterable
    {
        yield 'WordPress older than 7.0' => [AiClient::NEEDS_WORDPRESS, 'AI moderation needs WordPress 7.0 or later.'];
        yield 'AI turned off' => [AiClient::DISABLED, 'AI is turned off on this site.'];
        yield 'no provider with text generation' => [
            AiClient::NO_PROVIDER,
            'No AI provider with text generation is set up in Settings > Connectors.',
        ];
        yield 'a prevented prompt' => [AiClient::PREVENTED, 'The site prevented the request to the AI Client.'];
    }

    /**
     * @dataProvider unavailable
     */
    public function testWhenTheAiClientCannotAnswerTheResultSaysWhyAndNothingFailed(string $state, string $reason): void
    {
        $options = new InMemoryOptionStore();
        $client = new FakeAiClient(null, $state);
        $analysis = LlmProviders::analysis($client, new TokenUsage($options, new FixedClock(1_796_644_800_000)));

        $result = $analysis->moderate('Private words', self::CONFIG);

        $this->assertNull($result->isRejected);
        $this->assertSame($state, $result->unavailable);
        $this->assertSame($reason, $result->reason);
        $this->assertFalse($result->providerFailure(), 'No provider was asked: none failed.');
        $this->assertSame([], $client->requests);
        $this->assertNull($options->get(OptionNames::TOKEN_USAGE));
        $this->assertSame($state, $analysis->state(self::CONFIG));
    }

    public function testTheStateIsAskedForTheSavedParametersWithoutACommentsText(): void
    {
        $client = new FakeAiClient();
        $analysis = LlmProviders::analysis($client, null);

        $state = $analysis->state(['configJson' => ['max_tokens' => 64, 'model' => 'model-a']] + self::CONFIG);

        $this->assertSame(AiClient::READY, $state);
        $this->assertSame([], $client->requests, 'Nothing is sent to a model.');
        $this->assertSame(64, $client->asked[0]->maxTokens);
        $this->assertSame(['model-a'], $client->asked[0]->models);
        $this->assertSame('Check "" ().', $client->asked[0]->prompt);
    }

    public function testTheStateOfAConfigurationWithAnUnusableModelNameIsTheAiClients(): void
    {
        $client = new FakeAiClient(null, AiClient::NO_PROVIDER);

        $state = LlmProviders::analysis($client, null)
            ->state(['configJson' => ['model' => 'not a model name']] + self::CONFIG);

        $this->assertSame(AiClient::NO_PROVIDER, $state);
        $this->assertSame([], $client->asked[0]->models);
    }
}
