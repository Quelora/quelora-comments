<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation\Llm;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Moderation\Llm\AiClient;
use Quelora\Comments\Domain\Moderation\Llm\LlmProviders;
use Quelora\Comments\Domain\Moderation\Llm\ModerationAnalysis;
use Quelora\Comments\Domain\Moderation\Llm\SiteContentModerator;
use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Tests\Unit\Doubles\FakeAiClient;
use Quelora\Comments\Tests\Unit\Doubles\RecordingLlmProvider;

/**
 * The comment pipeline's moderation with the saved settings (specs/services.md §6.1, decision D24): the gate (the
 * module is on and WordPress's AI Client can answer), the model's rejection, and fail open or closed when a provider
 * that was asked gives no verdict, logged without the text.
 */
final class SiteContentModeratorTest extends TestCase
{
    /** @var list<string> */
    private array $log = [];

    /**
     * @param array<mixed> $config Over an enabled configuration.
     */
    private function moderator(RecordingLlmProvider $provider, array $config = []): SiteContentModerator
    {
        $config += ['enabled' => true, 'provider' => 'OpenAI', 'apiKey' => '', 'prompt' => 'Judge {text}'];

        return new SiteContentModerator(
            new ModerationAnalysis($provider),
            static fn (): array => $config,
            function (string $line): void {
                $this->log[] = $line;
            }
        );
    }

    public function testWhenDisabledNothingIsAsked(): void
    {
        $provider = new RecordingLlmProvider('Comment Rejected');

        $this->assertTrue($this->moderator($provider, ['enabled' => false])->moderate('Hi', '')->approved);
        $this->assertTrue($this->moderator($provider, ['enabled' => null])->moderate('Hi', '')->approved);
        $this->assertSame([], $provider->calls);
        $this->assertSame([], $this->log);
    }

    public function testNoKeyIsNeededToModerate(): void
    {
        $provider = new RecordingLlmProvider('Comment Rejected');

        $verdict = $this->moderator($provider, ['apiKey' => ''])->moderate('Hi', '');

        $this->assertFalse($verdict->approved);
        $this->assertCount(1, $provider->calls);
    }

    public function testARejectionCarriesTheModelsReason(): void
    {
        $provider = new RecordingLlmProvider('{"verdict":"Comment Rejected","reason":"No spam here."}');

        $verdict = $this->moderator($provider)->moderate('Buy now', 'No ads.');

        $this->assertFalse($verdict->approved);
        $this->assertSame('No spam here.', $verdict->reason);
        $this->assertSame("Judge Buy now\nAdditional rules for this article: No ads.", $provider->calls[0][1]);
        $this->assertSame([], $this->log);
    }

    public function testNoVerdictAcceptsTheCommentByDefaultAndLogsIt(): void
    {
        $verdict = $this->moderator(new RecordingLlmProvider('Private words of the author'))
            ->moderate('Private words of the author', '');

        $this->assertTrue($verdict->approved);
        $this->assertSame(
            [
                'Quelora Comments: LLM moderation gave no verdict, comment accepted. '
                . 'WordPress AI Client: the answer is not a verdict.',
            ],
            $this->log
        );
    }

    public function testNoVerdictRefusesTheCommentWhenTheSiteFailsClosed(): void
    {
        $moderator = $this->moderator(new RecordingLlmProvider(null), ['failClosed' => true]);

        try {
            $moderator->moderate('Private words', '');
            $this->fail('No failure.');
        } catch (ModerationFailure $failure) {
            $this->assertSame('The moderation provider gave no verdict.', $failure->getMessage());
        }
        $this->assertSame(
            [
                'Quelora Comments: LLM moderation gave no verdict, comment refused. '
                . 'WordPress AI Client: the answer has no text.',
            ],
            $this->log
        );
        $this->assertStringNotContainsString('Private words', implode("\n", $this->log));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function unavailable(): iterable
    {
        foreach ([false, true] as $failClosed) {
            $setting = $failClosed ? ', fail closed' : ', fail open';
            yield 'WordPress older than 7.0' . $setting => [AiClient::NEEDS_WORDPRESS, $failClosed];
            yield 'AI turned off' . $setting => [AiClient::DISABLED, $failClosed];
            yield 'no provider with text generation' . $setting => [AiClient::NO_PROVIDER, $failClosed];
            yield 'a prevented prompt' . $setting => [AiClient::PREVENTED, $failClosed];
        }
    }

    /**
     * @dataProvider unavailable
     */
    public function testWhenNothingCanAnswerTheTextPassesUncheckedAndUnlogged(string $state, bool $failClosed): void
    {
        $provider = new RecordingLlmProvider('Comment Rejected', 'WordPress AI Client', [0, 0, 0], $state);

        $verdict = $this->moderator($provider, ['failClosed' => $failClosed])->moderate('Private words', '');

        $this->assertTrue($verdict->approved, '`failClosed` is about a provider that fails: none was asked.');
        $this->assertSame([], $provider->calls);
        $this->assertSame([], $this->log);
    }

    public function testAModelNameThatIsNotOneIsAFailureThatFollowsTheFailSetting(): void
    {
        $client = new FakeAiClient();
        $moderator = fn (array $more): SiteContentModerator => new SiteContentModerator(
            LlmProviders::analysis($client, null),
            static fn (): array => ['enabled' => true, 'configJson' => ['model' => 'not a model']] + $more,
            function (string $line): void {
                $this->log[] = $line;
            }
        );

        $this->assertTrue($moderator([])->moderate('Hi', '')->approved);
        $this->assertSame(
            [
                'Quelora Comments: LLM moderation gave no verdict, comment accepted. '
                . 'WordPress AI Client: the configured model is not a valid model name.',
            ],
            $this->log
        );
        $this->assertSame([], $client->requests);
        $this->expectException(ModerationFailure::class);
        $moderator(['failClosed' => true])->moderate('Hi', '');
    }
}
