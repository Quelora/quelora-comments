<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation\Llm;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Moderation\Llm\ModerationAnalysis;
use Quelora\Comments\Domain\Moderation\Llm\SiteContentModerator;
use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Tests\Unit\Doubles\RecordingLlmProvider;

/**
 * The comment pipeline's moderation with the saved settings (specs/services.md §6.1, decision D24): the gate, the
 * model's rejection, and fail open or closed when there is no verdict, logged without key or text.
 */
final class SiteContentModeratorTest extends TestCase
{
    private const KEY = 'secret-llm-key';

    /** @var list<string> */
    private array $log = [];

    /**
     * @param array<mixed> $config Over an enabled OpenAI configuration with a key.
     */
    private function moderator(RecordingLlmProvider $provider, array $config = []): SiteContentModerator
    {
        $config += ['enabled' => true, 'provider' => 'OpenAI', 'apiKey' => self::KEY, 'prompt' => 'Judge {text}'];

        return new SiteContentModerator(
            new ModerationAnalysis(['openai' => $provider]),
            static fn (): array => $config,
            function (string $line): void {
                $this->log[] = $line;
            }
        );
    }

    public function testWithoutKeyOrWhenDisabledNothingIsAsked(): void
    {
        $provider = new RecordingLlmProvider('Comment Rejected');

        $this->assertTrue($this->moderator($provider, ['apiKey' => ''])->moderate('Hi', '')->approved);
        $this->assertTrue($this->moderator($provider, ['enabled' => false])->moderate('Hi', '')->approved);
        $this->assertTrue($this->moderator($provider, ['apiKey' => null])->moderate('Hi', '')->approved);
        $this->assertSame([], $provider->calls);
    }

    public function testARejectionCarriesTheModelsReason(): void
    {
        $provider = new RecordingLlmProvider('{"verdict":"Comment Rejected","reason":"No spam here."}');

        $verdict = $this->moderator($provider)->moderate('Buy now', 'No ads.');

        $this->assertFalse($verdict->approved);
        $this->assertSame('No spam here.', $verdict->reason);
        $this->assertSame("Judge Buy now\nAdditional rules for this article: No ads.", $provider->calls[0][2]);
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
                . 'OpenAI: the answer is not a verdict.',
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
            ['Quelora Comments: LLM moderation gave no verdict, comment refused. OpenAI: the answer has no message.'],
            $this->log
        );
        $this->assertStringNotContainsString(self::KEY, implode("\n", $this->log));
        $this->assertStringNotContainsString('Private words', implode("\n", $this->log));
    }

    public function testAProviderThePluginDoesNotKnowFollowsTheSameSetting(): void
    {
        $open = $this->moderator(new RecordingLlmProvider('x'), ['provider' => 'Confluence'])->moderate('Hi', '');

        $this->assertTrue($open->approved);
        $this->assertSame(
            ['Quelora Comments: LLM moderation gave no verdict, comment accepted. Provider not supported: Confluence'],
            $this->log
        );
        $this->expectException(ModerationFailure::class);
        $this->moderator(new RecordingLlmProvider('x'), ['provider' => 'Confluence', 'failClosed' => true])
            ->moderate('Hi', '');
    }
}
