<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation\Llm;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Moderation\Llm\AiClient;
use Quelora\Comments\Domain\Moderation\Llm\AiClientProvider;
use Quelora\Comments\Domain\Moderation\Llm\AiUnavailable;
use Quelora\Comments\Domain\Moderation\Llm\LlmOptions;
use Quelora\Comments\Domain\Moderation\Llm\LlmReply;
use Quelora\Comments\Domain\Moderation\Llm\VerdictFormat;
use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Tests\Unit\Doubles\FakeAiClient;

/**
 * The moderation's only provider, WordPress's AI Client (WordPress.org review of 2026-12-27): what a request holds
 * (the prompt, VerdictFormat's instruction and schema, the token limit, a bounded timeout, the preferred model), and
 * what comes back (the reply, a failure, or that nothing can answer).
 */
final class AiClientProviderTest extends TestCase
{
    public function testARequestIsThePromptWithTheVerdictFormatAndTheDefaults(): void
    {
        $client = new FakeAiClient(new LlmReply('{"verdict":"Comment Approved","reason":""}', 'model-a', 9, 3, 12));

        $reply = (new AiClientProvider($client))->complete([], 'Judge "Hi"');

        $this->assertSame('{"verdict":"Comment Approved","reason":""}', $reply->text);
        $this->assertSame(['model-a', 9, 3, 12], [
            $reply->model,
            $reply->promptTokens,
            $reply->completionTokens,
            $reply->totalTokens,
        ]);
        $this->assertCount(1, $client->requests);
        $request = $client->requests[0];
        $this->assertSame('Judge "Hi"', $request->prompt);
        $this->assertSame(VerdictFormat::INSTRUCTION, $request->instruction);
        $this->assertSame(VerdictFormat::schema(), $request->schema);
        $this->assertSame(1000, $request->maxTokens);
        $this->assertSame(5.0, $request->timeout);
        $this->assertSame([], $request->models, 'No model named: the AI Client chooses.');
    }

    public function testTheSettingsNameTheTokenLimitTheTimeoutAndAPreferredModel(): void
    {
        $client = new FakeAiClient();

        (new AiClientProvider($client))->complete(
            ['model' => 'gpt-6-luna', 'max_tokens' => '250', 'timeout' => 2500, 'temperature' => 0.2],
            'p'
        );

        $request = $client->requests[0];
        $this->assertSame(['gpt-6-luna'], $request->models);
        $this->assertSame(250, $request->maxTokens);
        $this->assertSame(2.5, $request->timeout);
    }

    /**
     * @return iterable<string, array{mixed, float}>
     */
    public static function timeouts(): iterable
    {
        yield 'a minute is capped' => [60000, LlmOptions::MAX_TIMEOUT];
        yield 'none is the default' => [null, 5.0];
        yield 'zero is the default' => [0, 5.0];
        yield 'negative is the default' => [-1, 5.0];
        yield 'not a number is the default' => ['soon', 5.0];
        yield 'a few milliseconds wait a second' => [10, LlmOptions::MIN_TIMEOUT];
    }

    /**
     * @dataProvider timeouts
     */
    public function testTheTimeoutIsNeverUnbounded(mixed $configured, float $seconds): void
    {
        $client = new FakeAiClient();

        (new AiClientProvider($client))->complete(['timeout' => $configured], 'p');

        $this->assertSame($seconds, $client->requests[0]->timeout);
    }

    public function testAModelNameThatIsNotOneFailsBeforeAnythingIsAsked(): void
    {
        $client = new FakeAiClient();

        try {
            (new AiClientProvider($client))->complete(['model' => 'models/../secret?key='], 'private text');
            $this->fail('No failure.');
        } catch (ModerationFailure $failure) {
            $this->assertSame(
                'WordPress AI Client: the configured model is not a valid model name.',
                $failure->getMessage()
            );
        }
        $this->assertSame([], $client->requests);
    }

    public function testAFailureOfTheAiClientIsTheProvidersFailure(): void
    {
        $client = new FakeAiClient(new ModerationFailure('WordPress AI Client: the provider failed (HTTP 500).'));

        $this->expectException(ModerationFailure::class);
        $this->expectExceptionMessage('WordPress AI Client: the provider failed (HTTP 500).');
        (new AiClientProvider($client))->complete([], 'p');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unavailable(): iterable
    {
        yield 'WordPress older than 7.0' => [AiClient::NEEDS_WORDPRESS];
        yield 'AI turned off' => [AiClient::DISABLED];
        yield 'no provider with text generation' => [AiClient::NO_PROVIDER];
        yield 'a prevented prompt' => [AiClient::PREVENTED];
    }

    /**
     * @dataProvider unavailable
     */
    public function testWhenNothingCanAnswerNothingIsSent(string $state): void
    {
        $client = new FakeAiClient(null, $state);
        $provider = new AiClientProvider($client);

        $this->assertSame($state, $provider->state(['max_tokens' => 40], 'p'));
        $this->assertSame(40, $client->asked[0]->maxTokens, 'The state is asked for the same request.');
        try {
            $provider->complete([], 'p');
            $this->fail('No exception.');
        } catch (AiUnavailable $unavailable) {
            $this->assertSame($state, $unavailable->state());
        }
        $this->assertSame([], $client->requests);
    }

    public function testTheNameIsTheAiClients(): void
    {
        $provider = new AiClientProvider(new FakeAiClient());

        $this->assertSame('WordPress AI Client', $provider->name());
        $this->assertSame(AiClient::READY, $provider->state([], 'p'));
    }
}
