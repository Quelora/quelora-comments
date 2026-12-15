<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Moderation\Llm\LlmProvider;
use Quelora\Comments\Domain\Moderation\Llm\LlmReply;
use Quelora\Comments\Domain\Moderation\Llm\ModerationAnalysis;
use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Domain\Moderation\TokenUsage;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\RecordingLlmProvider;

/**
 * Covers `moderateService.moderate` (specs/services.md §6.3): configuration checks, provider names (Defect D4),
 * the prompt with the post's rules (decision D23), the strict verdict (decision D24) and the token count (§24).
 */
final class ModerationAnalysisTest extends TestCase
{
    private const CONFIG = [
        'enabled' => true,
        'provider' => 'OpenAI',
        'apiKey' => 'test-key',
        'prompt' => 'Check "{text}" ({text}).',
        'configJson' => ['model' => 'test-model'],
    ];

    public function testAnIncompleteConfigurationIsRefused(): void
    {
        $result = (new ModerationAnalysis())->moderate('Hi', ['enabled' => true]);

        $this->assertNull($result->isRejected);
        $this->assertSame('Error validating client moderation configuration.', $result->reason);
        $this->assertFalse($result->providerFailure());
    }

    public function testDisabledModerationGivesNoVerdict(): void
    {
        $result = (new ModerationAnalysis())->moderate('Hi', ['enabled' => false] + self::CONFIG);

        $this->assertNull($result->isRejected);
        $this->assertSame('Moderation disabled.', $result->reason);
    }

    public function testUnknownProvidersAreNamedInTheAnswer(): void
    {
        $result = (new ModerationAnalysis())->moderate('Hi', ['provider' => 'Confluence'] + self::CONFIG);

        $this->assertNull($result->isRejected);
        $this->assertSame('Provider not supported: Confluence', $result->reason);
    }

    public function testAProviderWithoutImplementationOrFailingGivesNoVerdict(): void
    {
        $failing = new class implements LlmProvider {
            public function name(): string
            {
                return 'OpenAI';
            }

            public function complete(string $apiKey, array $configJson, string $prompt): LlmReply
            {
                throw new ModerationFailure('OpenAI: HTTP 401.');
            }
        };

        $missing = (new ModerationAnalysis())->moderate('Hi', self::CONFIG);
        $failed = (new ModerationAnalysis(['openai' => $failing]))->moderate('Hi', self::CONFIG);

        $this->assertSame('Error moderating with the provider.', $missing->reason);
        $this->assertSame('OpenAI: no implementation of the provider.', $missing->failure);
        $this->assertNull($failed->isRejected);
        $this->assertSame('Error moderating with the provider.', $failed->reason);
        $this->assertSame('OpenAI: HTTP 401.', $failed->failure);
    }

    public function testTheVerdictDecidesAndItsReasonIsTheReason(): void
    {
        $provider = new RecordingLlmProvider('{"verdict":"Comment Rejected","reason":"Insults."}');

        $result = (new ModerationAnalysis(['openai' => $provider]))->moderate('You fool', self::CONFIG);

        $this->assertTrue($result->isRejected);
        $this->assertSame('Insults.', $result->reason);
        $this->assertSame(
            [['test-key', ['model' => 'test-model'], 'Check "You fool" (You fool).']],
            $provider->calls
        );

        $approved = (new ModerationAnalysis(['openai' => new RecordingLlmProvider('Comment Approved.')]))
            ->moderate('Hello', self::CONFIG);
        $this->assertFalse($approved->isRejected);
    }

    public function testAReplyThatOnlyMentionsThePhraseIsNoVerdict(): void
    {
        // The original rejected on the substring; a model musing about the phrase decided nothing.
        $result = (new ModerationAnalysis(['openai' => new RecordingLlmProvider('Comment Rejected: insults.')]))
            ->moderate('You fool', self::CONFIG);

        $this->assertNull($result->isRejected);
        $this->assertSame('Error moderating with the provider.', $result->reason);
        $this->assertSame('OpenAI: the answer is not a verdict.', $result->failure);
    }

    public function testAnAnswerWithoutTextIsNoVerdict(): void
    {
        $result = (new ModerationAnalysis(['openai' => new RecordingLlmProvider(null)]))->moderate('Hi', self::CONFIG);

        $this->assertNull($result->isRejected);
        $this->assertSame('OpenAI: the answer has no message.', $result->failure);
    }

    public function testThePostsRulesAreAppendedAfterTheSitePrompt(): void
    {
        $provider = new RecordingLlmProvider('Comment Approved');
        $analysis = new ModerationAnalysis(['openai' => $provider]);

        $analysis->moderate('Hi {text}', self::CONFIG, 'No links. Keep {text} literal.');
        $analysis->moderate('Hi', self::CONFIG, '   ');

        $this->assertSame(
            "Check \"Hi {text}\" (Hi {text}).\nAdditional rules for this article: No links. Keep {text} literal.",
            $provider->calls[0][2]
        );
        $this->assertSame('Check "Hi" (Hi).', $provider->calls[1][2], 'A blank post prompt adds nothing.');
    }

    public function testAnEmptyPromptIsTheSettingsScreensDefault(): void
    {
        $openai = new RecordingLlmProvider('Comment Approved');
        $gemini = new RecordingLlmProvider('Comment Approved', 'Gemini');
        $analysis = new ModerationAnalysis(['openai' => $openai, 'gemini' => $gemini]);

        $analysis->moderate('Hi', ['prompt' => ''] + self::CONFIG);
        $analysis->moderate('Hi', ['provider' => 'Gemini', 'prompt' => null] + self::CONFIG);

        $this->assertSame(str_replace('{text}', 'Hi', ModerationAnalysis::OPENAI_PROMPT), $openai->calls[0][2]);
        $this->assertSame(str_replace('{text}', 'Hi', ModerationAnalysis::DEFAULT_PROMPT), $gemini->calls[0][2]);
        $this->assertStringStartsWith('Analyze the following comment: "Hi."', $openai->calls[0][2]);
    }

    public function testDeepseekHasBothNamesAndOptionsMayBeJsonText(): void
    {
        $provider = new RecordingLlmProvider('Comment Approved.', 'DeepSeek');
        $analysis = new ModerationAnalysis(['deepseek' => $provider]);

        $current = ['provider' => 'DeepSeek', 'configJson' => '{"model":"deepseek-flash"}'];
        $analysis->moderate('x', $current + self::CONFIG);
        $legacy = ['provider' => 'Deep', 'configJson' => '', 'config' => ['model' => 'old']];
        $analysis->moderate('x', $legacy + self::CONFIG);

        $this->assertCount(2, $provider->calls);
        $this->assertSame(['model' => 'deepseek-flash'], $provider->calls[0][1]);
        $this->assertSame(['model' => 'old'], $provider->calls[1][1], 'The legacy `config` object.');
    }

    public function testTheTokensOfEveryAnsweredRequestAreCountedPerDay(): void
    {
        $options = new InMemoryOptionStore();
        $usage = new TokenUsage($options, new FixedClock(1_796_644_800_000));
        $answered = new RecordingLlmProvider('Comment Approved', 'OpenAI', [100, 5, 105]);
        $unparsed = new RecordingLlmProvider('Maybe.', 'Grok', [80, 30, 110]);
        $silent = new RecordingLlmProvider('Comment Approved', 'Gemini', [0, 0, 0]);
        $analysis = new ModerationAnalysis(['openai' => $answered, 'grok' => $unparsed, 'gemini' => $silent], $usage);

        $analysis->moderate('a', self::CONFIG);
        $analysis->moderate('b', self::CONFIG);
        $analysis->moderate('c', ['provider' => 'Grok'] + self::CONFIG);
        $analysis->moderate('d', ['provider' => 'Gemini'] + self::CONFIG);

        $this->assertSame(
            [
                '2026-12-07' => [
                    "OpenAI\ttest-model\tmoderation" => [200, 10, 210, 2],
                    "Grok\ttest-model\tmoderation" => [80, 30, 110, 1],
                ],
            ],
            $options->get(OptionNames::TOKEN_USAGE)
        );
    }
}
