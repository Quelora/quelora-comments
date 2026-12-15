<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation\Llm;

use Quelora\Comments\Domain\Moderation\Llm\ModerationAnalysis;
use Quelora\Comments\Domain\Moderation\Llm\OpenAiProvider;
use Quelora\Comments\Domain\Moderation\Llm\VerdictFormat;
use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * The OpenAI provider (specs/services.md §6.4, decision D24) on recorded answers: the request it sends, the verdicts
 * and tokens it gives, and a failure for each answer that is not a verdict.
 */
final class OpenAiProviderTest extends LlmProviderTestCase
{
    public function testTheRequestAsksForAStructuredVerdictWithTheCurrentDefaults(): void
    {
        $http = RecordedRemoteHttp::llm('openai-approved.json');

        (new OpenAiProvider($this->transport($http)))->complete(self::KEY, [], 'Judge "Hello".');

        $this->assertCount(1, $http->requests);
        $request = $http->requests[0];
        $this->assertSame('https://api.openai.com/v1/chat/completions', $request['url']);
        $this->assertSame(['Authorization' => 'Bearer ' . self::KEY], $request['headers']);
        $this->assertSame(10.0, $request['timeout'], 'The original 60 s, capped.');
        $this->assertSame(
            [
                'model' => 'gpt-6-luna',
                'messages' => [
                    ['role' => 'system', 'content' => VerdictFormat::INSTRUCTION],
                    ['role' => 'user', 'content' => 'Judge "Hello".'],
                ],
                'max_completion_tokens' => 4096,
                'reasoning_effort' => 'none',
                'response_format' => [
                    'type' => 'json_schema',
                    'json_schema' => [
                        'name' => 'moderation_verdict',
                        'strict' => true,
                        'schema' => VerdictFormat::schema(),
                    ],
                ],
            ],
            $request['body']
        );
    }

    public function testTheConfigurationSetsModelLimitsSamplingReasoningAndTimeout(): void
    {
        $http = RecordedRemoteHttp::llm('openai-approved.json');
        $config = [
            'model' => 'gpt-4.1-mini',
            'temperature' => '0.2',
            'max_tokens' => 300,
            'reasoning_effort' => null,
            'timeout' => 5000,
            'max_retries' => 3,
        ];

        (new OpenAiProvider($this->transport($http)))->complete(self::KEY, $config, 'p');

        $body = $http->requests[0]['body'];
        $this->assertSame('gpt-4.1-mini', $body['model']);
        $this->assertSame(0.2, $body['temperature']);
        $this->assertSame(300, $body['max_completion_tokens']);
        $this->assertArrayNotHasKey('reasoning_effort', $body, 'A configured null leaves it out.');
        $this->assertArrayNotHasKey('max_tokens', $body);
        $this->assertSame(5.0, $http->requests[0]['timeout']);
    }

    public function testZeroAndOversizedValuesFallBackOrAreCapped(): void
    {
        $http = RecordedRemoteHttp::llm('openai-approved.json');

        (new OpenAiProvider($this->transport($http)))
            ->complete(self::KEY, ['max_tokens' => 0, 'timeout' => 120000, 'model' => ''], 'p');

        $this->assertSame(4096, $http->requests[0]['body']['max_completion_tokens'], 'parseInt(0 || 4096)');
        $this->assertSame('gpt-6-luna', $http->requests[0]['body']['model']);
        $this->assertSame(10.0, $http->requests[0]['timeout']);
    }

    public function testAnApprovalAndARejectionAreReadAndTheirTokensCounted(): void
    {
        $approved = $this->moderate(
            new OpenAiProvider($this->transport(RecordedRemoteHttp::llm('openai-approved.json'))),
            'Hello'
        );
        $rejected = $this->moderate(
            new OpenAiProvider($this->transport(RecordedRemoteHttp::llm('openai-rejected.json'))),
            'You fool'
        );

        $this->assertFalse($approved->isRejected);
        $this->assertSame('Comment Approved', $approved->reason);
        $this->assertTrue($rejected->isRejected);
        $this->assertSame('The comment insults another reader.', $rejected->reason);
        $this->assertSame(
            ['2026-12-07' => ["OpenAI\tgpt-6-luna\tmoderation" => [420, 26, 446, 2]]],
            $this->recordedTokens()
        );
    }

    public function testTheBarePhraseOfAModelThatIgnoresTheFormatStillCounts(): void
    {
        $result = $this->moderate(
            new OpenAiProvider($this->transport(RecordedRemoteHttp::llm('openai-bare-phrase.json'))),
            'Buy now'
        );

        $this->assertTrue($result->isRejected);
        $this->assertSame('Comment Rejected', $result->reason);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function noVerdicts(): iterable
    {
        yield 'prose mentioning the phrase' => ['openai-prose.json', 'OpenAI: the answer is not a verdict.'];
        yield 'cut by the token limit' => ['openai-truncated.json', 'OpenAI: the answer is not a verdict.'];
        yield 'another verdict word' => ['openai-wrong-verdict.json', 'OpenAI: the answer is not a verdict.'];
        yield 'a refusal' => ['openai-refusal.json', 'OpenAI: the model refused to answer.'];
        yield 'no choices' => ['openai-no-choices.json', 'OpenAI: the answer has no message.'];
    }

    /**
     * @dataProvider noVerdicts
     */
    public function testAnAnswerThatIsNotAVerdictGivesNoneButItsTokensCount(string $fixture, string $failure): void
    {
        $result = $this->moderate(new OpenAiProvider($this->transport(RecordedRemoteHttp::llm($fixture))), 'Hi');

        $this->assertNull($result->isRejected);
        $this->assertSame(ModerationAnalysis::PROVIDER_ERROR, $result->reason);
        $this->assertSame($failure, $result->failure);
        $this->assertNotSame([], $this->recordedTokens(), 'The spent tokens are counted.');
    }

    public function testAnAnswerWithoutUsageCountsNothing(): void
    {
        $result = $this->moderate(
            new OpenAiProvider($this->transport(RecordedRemoteHttp::llm('openai-no-usage.json'))),
            'Hi'
        );

        $this->assertFalse($result->isRejected);
        $this->assertSame([], $this->recordedTokens());
    }

    /**
     * @return iterable<string, array{RecordedRemoteHttp, string}>
     */
    public static function failures(): iterable
    {
        yield 'invalid key' => [RecordedRemoteHttp::llm('openai-error-401.json', 401), 'OpenAI: HTTP 401.'];
        yield 'rate limited twice' => [RecordedRemoteHttp::llm('openai-error-429.json', 429), 'OpenAI: HTTP 429.'];
        yield 'server error twice' => [RecordedRemoteHttp::llm('openai-error-500.json', 500), 'OpenAI: HTTP 500.'];
        yield 'proxy page' => [RecordedRemoteHttp::llm('proxy-error.html'), 'OpenAI: the answer is not JSON.'];
        yield 'timeout' => [
            RecordedRemoteHttp::failing('http_request_failed: cURL error 28: Operation timed out after 10001 ms'),
            'OpenAI: http_request_failed: cURL error 28: Operation timed out after 10001 ms',
        ];
    }

    /**
     * @dataProvider failures
     */
    public function testEveryProviderFailureGivesNoVerdictAndCountsNothing(
        RecordedRemoteHttp $http,
        string $failure
    ): void {
        $result = $this->moderate(new OpenAiProvider($this->transport($http)), 'Hi');

        $this->assertNull($result->isRejected);
        $this->assertSame(ModerationAnalysis::PROVIDER_ERROR, $result->reason);
        $this->assertSame($failure, $result->failure);
        $this->assertSame([], $this->recordedTokens());
    }

    public function testTheProvidersErrorTextIsNotKeptSinceItMayEchoTheKey(): void
    {
        $result = $this->moderate(
            new OpenAiProvider($this->transport(RecordedRemoteHttp::llm('openai-error-401.json', 401))),
            'Hi'
        );

        $this->assertStringNotContainsString('sk-test', (string) $result->failure);
    }

    public function testATransportMessageNeverNamesTheKey(): void
    {
        $http = RecordedRemoteHttp::failing('http_request_failed: header Bearer ' . self::KEY . ' refused');

        try {
            (new OpenAiProvider($this->transport($http)))->complete(self::KEY, [], 'p');
            $this->fail('No failure.');
        } catch (ModerationFailure $failure) {
            $this->assertStringNotContainsString(self::KEY, $failure->getMessage());
            $this->assertStringContainsString('***', $failure->getMessage());
        }
    }

    public function testWithoutAKeyOrWithAnInvalidModelNothingIsSent(): void
    {
        $http = RecordedRemoteHttp::llm('openai-approved.json');
        $provider = new OpenAiProvider($this->transport($http));

        foreach ([['', []], [self::KEY, ['model' => 'gpt/../../v1/files']], [self::KEY, ['model' => ['x']]]] as $case) {
            try {
                $provider->complete($case[0], $case[1], 'p');
                $this->fail('No failure.');
            } catch (ModerationFailure $failure) {
                $this->assertStringStartsWith('OpenAI: ', $failure->getMessage());
            }
        }
        $this->assertSame([], $http->requests);
    }
}
