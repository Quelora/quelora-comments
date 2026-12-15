<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation\Llm;

use Quelora\Comments\Domain\Moderation\Llm\DeepSeekProvider;
use Quelora\Comments\Domain\Moderation\Llm\ModerationAnalysis;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * The DeepSeek provider (specs/services.md §6.4, decision D24) on recorded answers, under both names the settings
 * may hold (`DeepSeek`, the original's `Deep`).
 */
final class DeepSeekProviderTest extends LlmProviderTestCase
{
    public function testTheRequestTurnsThinkingOffAndAsksForJson(): void
    {
        $http = RecordedRemoteHttp::llm('deepseek-approved.json');

        (new DeepSeekProvider($this->transport($http)))->complete(self::KEY, ['timeout' => 5000], 'Judge "Hi".');

        $request = $http->requests[0];
        $this->assertSame('https://api.deepseek.com/chat/completions', $request['url']);
        $this->assertSame(['Authorization' => 'Bearer ' . self::KEY], $request['headers']);
        $this->assertSame(5.0, $request['timeout']);
        $this->assertSame('deepseek-flash', $request['body']['model']);
        $this->assertSame(1000, $request['body']['max_tokens']);
        $this->assertSame(['type' => 'disabled'], $request['body']['thinking']);
        $this->assertSame(['type' => 'json_object'], $request['body']['response_format']);
        $this->assertArrayNotHasKey('temperature', $request['body']);
        $this->assertSame('Judge "Hi".', $request['body']['messages'][1]['content']);
    }

    public function testThinkingCanBeConfiguredOrLeftOut(): void
    {
        $http = RecordedRemoteHttp::llm('deepseek-approved.json');
        $provider = new DeepSeekProvider($this->transport($http));

        $provider->complete(self::KEY, ['thinking' => ['type' => 'enabled'], 'reasoning_effort' => 'low'], 'p');
        $provider->complete(self::KEY, ['thinking' => null], 'p');

        $this->assertSame(['type' => 'enabled'], $http->requests[0]['body']['thinking']);
        $this->assertSame('low', $http->requests[0]['body']['reasoning_effort']);
        $this->assertArrayNotHasKey('thinking', $http->requests[1]['body']);
    }

    public function testAnApprovalAndARejectionAreReadUnderBothNamesAndTheirTokensCounted(): void
    {
        $approved = $this->moderate(
            new DeepSeekProvider($this->transport(RecordedRemoteHttp::llm('deepseek-approved.json'))),
            'Hi',
            ['provider' => 'DeepSeek']
        );
        $analysis = new ModerationAnalysis([
            'deepseek' => new DeepSeekProvider($this->transport(RecordedRemoteHttp::llm('deepseek-rejected.json'))),
        ]);
        $rejected = $analysis->moderate('x', ['enabled' => true, 'provider' => 'Deep', 'apiKey' => self::KEY]);

        $this->assertFalse($approved->isRejected, 'Line breaks around the JSON are fine.');
        $this->assertTrue($rejected->isRejected, 'An extra key is ignored.');
        $this->assertSame('Discriminatory language.', $rejected->reason);
        $this->assertSame(
            ['2026-12-07' => ["DeepSeek\tdeepseek-flash\tmoderation" => [198, 15, 213, 1]]],
            $this->recordedTokens()
        );
    }

    public function testAJsonListIsNoVerdict(): void
    {
        $result = $this->moderate(
            new DeepSeekProvider($this->transport(RecordedRemoteHttp::llm('deepseek-list.json'))),
            'Hi',
            ['provider' => 'DeepSeek']
        );

        $this->assertNull($result->isRejected);
        $this->assertSame('DeepSeek: the answer is not a verdict.', $result->failure);
    }

    public function testAnHttpErrorOrATimeoutGivesNoVerdict(): void
    {
        $refused = $this->moderate(
            new DeepSeekProvider($this->transport(RecordedRemoteHttp::llm('deepseek-error-402.json', 402))),
            'Hi',
            ['provider' => 'DeepSeek']
        );
        $timeout = $this->moderate(
            new DeepSeekProvider($this->transport(RecordedRemoteHttp::failing('http_request_failed: timed out'))),
            'Hi',
            ['provider' => 'DeepSeek']
        );

        $this->assertSame('DeepSeek: HTTP 402.', $refused->failure);
        $this->assertSame('DeepSeek: http_request_failed: timed out', $timeout->failure);
        $this->assertSame(ModerationAnalysis::PROVIDER_ERROR, $timeout->reason);
    }
}
