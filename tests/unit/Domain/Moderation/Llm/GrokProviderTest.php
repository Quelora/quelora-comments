<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation\Llm;

use Quelora\Comments\Domain\Moderation\Llm\GrokProvider;
use Quelora\Comments\Domain\Moderation\Llm\ModerationAnalysis;
use Quelora\Comments\Domain\Moderation\Llm\VerdictFormat;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * The Grok provider (specs/services.md §6.4, decision D24) on recorded answers.
 */
final class GrokProviderTest extends LlmProviderTestCase
{
    public function testTheRequestGoesToXaiWithAStructuredVerdictAndNoReasoningSetting(): void
    {
        $http = RecordedRemoteHttp::llm('grok-approved.json');

        (new GrokProvider($this->transport($http)))->complete(self::KEY, ['temperature' => 0.7], 'Judge "Hi".');

        $request = $http->requests[0];
        $this->assertSame('https://api.x.ai/v1/chat/completions', $request['url']);
        $this->assertSame(['Authorization' => 'Bearer ' . self::KEY], $request['headers']);
        $this->assertSame(10.0, $request['timeout'], 'The original 30 s, capped.');
        $this->assertSame('grok-4.20-0309-non-reasoning', $request['body']['model']);
        $this->assertSame(0.7, $request['body']['temperature']);
        $this->assertSame(1000, $request['body']['max_tokens']);
        $this->assertArrayNotHasKey('reasoning_effort', $request['body']);
        $this->assertSame('json_schema', $request['body']['response_format']['type']);
        $this->assertSame(VerdictFormat::schema(), $request['body']['response_format']['json_schema']['schema']);
        $this->assertSame(VerdictFormat::INSTRUCTION, $request['body']['messages'][0]['content']);
    }

    public function testAConfiguredReasoningEffortIsSent(): void
    {
        $http = RecordedRemoteHttp::llm('grok-approved.json');

        (new GrokProvider($this->transport($http)))->complete(self::KEY, ['reasoning_effort' => 'low'], 'p');

        $this->assertSame('low', $http->requests[0]['body']['reasoning_effort']);
    }

    public function testAnApprovalAndARejectionAreReadAndTheirTokensCounted(): void
    {
        $approved = $this->moderate(
            new GrokProvider($this->transport(RecordedRemoteHttp::llm('grok-approved.json'))),
            'Hola'
        );
        $rejected = $this->moderate(
            new GrokProvider($this->transport(RecordedRemoteHttp::llm('grok-rejected.json'))),
            'Compra ya'
        );

        $this->assertFalse($approved->isRejected);
        $this->assertTrue($rejected->isRejected);
        $this->assertSame('El comentario contiene spam.', $rejected->reason);
        $this->assertSame(
            ['2026-12-07' => ["Grok\tgrok-4.20-0309-non-reasoning\tmoderation" => [466, 27, 493, 2]]],
            $this->recordedTokens()
        );
    }

    public function testAnUnknownModelIsAnHttpFailure(): void
    {
        $http = RecordedRemoteHttp::llm('grok-error-400.json', 400);

        $result = $this->moderate(new GrokProvider($this->transport($http)), 'Hi', ['configJson' => [
            'model' => 'grok-3-beta',
        ]]);

        $this->assertNull($result->isRejected);
        $this->assertSame(ModerationAnalysis::PROVIDER_ERROR, $result->reason);
        $this->assertSame('Grok: HTTP 400.', $result->failure);
        $this->assertCount(1, $http->requests, 'A 400 is not retried.');
        $this->assertSame('grok-3-beta', $http->requests[0]['body']['model']);
    }

    public function testAMalformedAnswerAndATimeoutGiveNoVerdict(): void
    {
        $malformed = $this->moderate(
            new GrokProvider($this->transport(RecordedRemoteHttp::llm('proxy-error.html'))),
            'Hi'
        );
        $timeout = $this->moderate(
            new GrokProvider($this->transport(RecordedRemoteHttp::failing('http_request_failed: cURL error 28'))),
            'Hi'
        );

        $this->assertSame('Grok: the answer is not JSON.', $malformed->failure);
        $this->assertSame('Grok: http_request_failed: cURL error 28', $timeout->failure);
        $this->assertNull($timeout->isRejected);
        $this->assertSame([], $this->recordedTokens());
    }
}
