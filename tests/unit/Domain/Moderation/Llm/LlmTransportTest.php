<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation\Llm;

use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * The providers' requests (specs/services.md §6.5): at most one retry, on 429 or 5xx only, after 500 ms, within
 * the same time budget.
 */
final class LlmTransportTest extends LlmProviderTestCase
{
    public function testARateLimitedRequestIsRetriedOnceAfterHalfASecondWithTheTimeLeft(): void
    {
        $http = RecordedRemoteHttp::llm('openai-error-429.json', 429)
            ->then(RecordedRemoteHttp::llm('openai-approved.json'));

        // Started at 100 s, refused at 101.5 s.
        $answer = $this->transport($http, [100.0, 101.5])->post('OpenAI', 'https://x.test', [], [], 10.0, self::KEY);

        $this->assertSame('chatcmpl-synthetic-0001', $answer['id']);
        $this->assertCount(2, $http->requests);
        $this->assertSame([0.5], $this->sleeps);
        $this->assertSame([10.0, 8.0], array_column($http->requests, 'timeout'));
    }

    public function testASecondServerErrorFails(): void
    {
        $http = RecordedRemoteHttp::llm('openai-error-500.json', 500);

        try {
            $this->transport($http)->post('OpenAI', 'https://x.test', [], [], 5.0, self::KEY);
            $this->fail('No failure.');
        } catch (ModerationFailure $failure) {
            $this->assertSame('OpenAI: HTTP 500.', $failure->getMessage());
        }
        $this->assertCount(2, $http->requests);
    }

    public function testClientErrorsAndTimeoutsAreNotRetried(): void
    {
        $answers = [
            RecordedRemoteHttp::llm('openai-error-401.json', 401),
            RecordedRemoteHttp::failing('cURL error 28'),
        ];
        foreach ($answers as $http) {
            try {
                $this->transport($http)->post('OpenAI', 'https://x.test', [], [], 5.0, self::KEY);
                $this->fail('No failure.');
            } catch (ModerationFailure $failure) {
                $this->assertCount(1, $http->requests);
            }
        }
        $this->assertSame([], $this->sleeps);
    }

    public function testNoRetryWhenLessThanASecondWouldBeLeft(): void
    {
        $http = RecordedRemoteHttp::llm('gemini-error-503.json', 503);

        try {
            $this->transport($http, [100.0, 108.6])->post('Gemini', 'https://x.test', [], [], 10.0, self::KEY);
            $this->fail('No failure.');
        } catch (ModerationFailure $failure) {
            $this->assertSame('Gemini: HTTP 503.', $failure->getMessage());
        }
        $this->assertCount(1, $http->requests);
        $this->assertSame([], $this->sleeps);
    }
}
