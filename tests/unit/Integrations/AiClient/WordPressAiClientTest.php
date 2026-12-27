<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\AiClient;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Moderation\Llm\AiClient;
use Quelora\Comments\Domain\Moderation\Llm\AiRequest;
use Quelora\Comments\Domain\Moderation\Llm\AiUnavailable;
use Quelora\Comments\Domain\Moderation\Llm\LlmProviders;
use Quelora\Comments\Domain\Moderation\Llm\SiteContentModerator;
use Quelora\Comments\Domain\Moderation\Llm\VerdictFormat;
use Quelora\Comments\Integrations\AiClient\WordPressAiClient;

/**
 * The AI Client's adapter on a WordPress that has no AI Client (older than 7.0, which the plugin still supports):
 * this suite runs without WordPress, so `wp_ai_client_prompt()` does not exist here either. Nothing is asked, no
 * function of WordPress 7.0 is called, and AI moderation that is on lets the text pass.
 *
 * With the AI Client: tests/integration/Integrations/AiClient/WordPressAiClientTest.php.
 */
final class WordPressAiClientTest extends TestCase
{
    protected function setUp(): void
    {
        self::assertFalse(function_exists('wp_ai_client_prompt'), 'This suite runs without the AI Client.');
    }

    public function testWithoutTheAiClientNothingCanAnswerAndThereIsNoConnectorsScreen(): void
    {
        $client = new WordPressAiClient();
        $request = new AiRequest('Judge "Hi"', VerdictFormat::INSTRUCTION, VerdictFormat::schema(), 1000, 5.0);

        self::assertFalse(WordPressAiClient::present());
        self::assertSame('', WordPressAiClient::connectorsUrl());
        self::assertSame(AiClient::NEEDS_WORDPRESS, $client->state($request));
        try {
            $client->generate($request);
            self::fail('Nothing can answer.');
        } catch (AiUnavailable $unavailable) {
            self::assertSame(AiClient::NEEDS_WORDPRESS, $unavailable->state());
        }
    }

    public function testAiModerationThatIsOnLetsTheTextPassWithoutALogLineEvenFailingClosed(): void
    {
        $log = [];
        $moderator = new SiteContentModerator(
            LlmProviders::analysis(new WordPressAiClient(), null),
            static fn (): array => ['enabled' => true, 'prompt' => 'Judge "{text}"', 'failClosed' => true],
            static function (string $line) use (&$log): void {
                $log[] = $line;
            }
        );

        $verdict = $moderator->moderate('A comment on WordPress 6.6', '');

        self::assertTrue($verdict->approved);
        self::assertSame([], $log);
    }
}
