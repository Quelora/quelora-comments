<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation\Llm;

use Quelora\Comments\Domain\Moderation\Llm\GeminiProvider;
use Quelora\Comments\Domain\Moderation\Llm\ModerationAnalysis;
use Quelora\Comments\Domain\Moderation\Llm\VerdictFormat;
use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * The Gemini provider (specs/services.md §6.4, decision D24) on recorded `generateContent` answers.
 */
final class GeminiProviderTest extends LlmProviderTestCase
{
    public function testTheRequestCarriesTheKeyInAHeaderAndAsksForTheVerdictSchema(): void
    {
        $http = RecordedRemoteHttp::llm('gemini-approved.json');

        (new GeminiProvider($this->transport($http)))->complete(self::KEY, [], 'Judge "Hi".');

        $request = $http->requests[0];
        $this->assertSame(
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash-lite:generateContent',
            $request['url']
        );
        $this->assertStringNotContainsString('key=', $request['url']);
        $this->assertSame(['x-goog-api-key' => self::KEY], $request['headers']);
        $this->assertSame(10.0, $request['timeout']);
        $this->assertSame(
            [
                'systemInstruction' => ['parts' => [['text' => VerdictFormat::INSTRUCTION]]],
                'contents' => [['role' => 'user', 'parts' => [['text' => 'Judge "Hi".']]]],
                'generationConfig' => [
                    'maxOutputTokens' => 1000,
                    'responseMimeType' => 'application/json',
                    'responseSchema' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'verdict' => ['type' => 'STRING', 'enum' => ['Comment Approved', 'Comment Rejected']],
                            'reason' => ['type' => 'STRING'],
                        ],
                        'required' => ['verdict', 'reason'],
                    ],
                ],
            ],
            $request['body']
        );
    }

    public function testTheConfigurationSetsSamplingThinkingAndTheModel(): void
    {
        $http = RecordedRemoteHttp::llm('gemini-approved.json');
        $config = [
            'model' => 'gemini-2.5-flash',
            'temperature' => 0.7,
            'topP' => 0.9,
            'topK' => 40,
            'maxOutputTokens' => 256,
            'thinkingConfig' => ['thinkingLevel' => 'low'],
            'timeout' => 3000,
        ];

        (new GeminiProvider($this->transport($http)))->complete(self::KEY, $config, 'p');

        $request = $http->requests[0];
        $this->assertStringContainsString('/models/gemini-2.5-flash:generateContent', $request['url']);
        $generation = $request['body']['generationConfig'];
        $this->assertSame(
            [0.7, 0.9, 40, 256, ['thinkingLevel' => 'low']],
            [
                $generation['temperature'],
                $generation['topP'],
                $generation['topK'],
                $generation['maxOutputTokens'],
                $generation['thinkingConfig'],
            ]
        );
        $this->assertSame(3.0, $request['timeout']);
    }

    public function testTheTextJoinsTheAnswerPartsWithoutThoughtsAndThinkingTokensCount(): void
    {
        $approved = $this->moderate(
            new GeminiProvider($this->transport(RecordedRemoteHttp::llm('gemini-approved.json'))),
            'Hi'
        );
        $rejected = $this->moderate(
            new GeminiProvider($this->transport(RecordedRemoteHttp::llm('gemini-rejected.json'))),
            'You fool'
        );

        $this->assertFalse($approved->isRejected);
        $this->assertTrue($rejected->isRejected);
        $this->assertSame('The comment attacks another reader.', $rejected->reason);
        // 240 + 13 = 253, and 250 + (18 + 40 thinking) = 308.
        $this->assertSame(
            ['2026-12-07' => ["Gemini\tgemini-3.1-flash-lite\tmoderation" => [490, 71, 561, 2]]],
            $this->recordedTokens()
        );
    }

    /**
     * @return iterable<string, array{RecordedRemoteHttp, string}>
     */
    public static function noVerdicts(): iterable
    {
        yield 'blocked prompt' => [
            RecordedRemoteHttp::llm('gemini-blocked.json'),
            'Gemini: the prompt was blocked (PROHIBITED_CONTENT).',
        ];
        yield 'token limit spent thinking' => [
            RecordedRemoteHttp::llm('gemini-max-tokens.json'),
            'Gemini: the candidate has no text (finish reason MAX_TOKENS).',
        ];
        yield 'invalid key' => [RecordedRemoteHttp::llm('gemini-error-400.json', 400), 'Gemini: HTTP 400.'];
        yield 'overloaded twice' => [RecordedRemoteHttp::llm('gemini-error-503.json', 503), 'Gemini: HTTP 503.'];
        yield 'proxy page' => [RecordedRemoteHttp::llm('proxy-error.html', 502), 'Gemini: HTTP 502.'];
        yield 'timeout' => [
            RecordedRemoteHttp::failing('http_request_failed: cURL error 28: Operation timed out'),
            'Gemini: http_request_failed: cURL error 28: Operation timed out',
        ];
    }

    /**
     * @dataProvider noVerdicts
     */
    public function testEveryAnswerWithoutAVerdictGivesNone(RecordedRemoteHttp $http, string $failure): void
    {
        $result = $this->moderate(new GeminiProvider($this->transport($http)), 'Hi');

        $this->assertNull($result->isRejected);
        $this->assertSame(ModerationAnalysis::PROVIDER_ERROR, $result->reason);
        $this->assertSame($failure, $result->failure);
    }

    public function testABlockedPromptStillCountsItsTokens(): void
    {
        $this->moderate(new GeminiProvider($this->transport(RecordedRemoteHttp::llm('gemini-blocked.json'))), 'x');

        $this->assertSame(
            ['2026-12-07' => ["Gemini\tgemini-3.1-flash-lite\tmoderation" => [231, 0, 231, 1]]],
            $this->recordedTokens()
        );
    }

    public function testTheModelNameIsEncodedInThePath(): void
    {
        $http = RecordedRemoteHttp::llm('gemini-approved.json');
        $provider = new GeminiProvider($this->transport($http));

        $provider->complete(self::KEY, ['model' => 'tuned:v2'], 'p');

        $this->assertStringEndsWith('/models/tuned%3Av2:generateContent', $http->requests[0]['url']);
        $this->expectException(ModerationFailure::class);
        $provider->complete(self::KEY, ['model' => 'x/../../files?'], 'p');
    }
}
