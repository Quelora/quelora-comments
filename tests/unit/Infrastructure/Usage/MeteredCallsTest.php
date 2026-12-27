<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Usage;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Moderation\Llm\AiClient;
use Quelora\Comments\Domain\Moderation\Llm\AiRequest;
use Quelora\Comments\Domain\Moderation\Llm\AiUnavailable;
use Quelora\Comments\Domain\Moderation\Llm\LlmReply;
use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteResponse;
use Quelora\Comments\Infrastructure\Usage\ExternalSpend;
use Quelora\Comments\Infrastructure\Usage\MeteredAiClient;
use Quelora\Comments\Infrastructure\Usage\MeteredRemoteHttp;
use Quelora\Comments\Integrations\Translation\MeteredDetector;
use Quelora\Comments\Integrations\Translation\MeteredTranslator;
use Quelora\Comments\Integrations\Translation\TranslationProviders;
use Quelora\Comments\Tests\Unit\Doubles\FakeAiClient;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * The metering wrappers change nothing of the calls they report: the request and the answer go through as they are,
 * and without WordPress (these tests) the report is silent. The integration suite checks what is counted.
 */
final class MeteredCallsTest extends TestCase
{
    public function testTheServicesAreTheDocumentedOnes(): void
    {
        self::assertSame(
            ['translation', 'language', 'giphy', 'captcha', 'moderation', 'email', 'push'],
            ExternalSpend::SERVICES
        );
    }

    public function testTheTranslationProvidersAreMetered(): void
    {
        $http = RecordedRemoteHttp::body('{}');
        foreach (TranslationProviders::translators($http, null) as $translator) {
            self::assertInstanceOf(MeteredTranslator::class, $translator);
        }
        foreach (TranslationProviders::detectors($http, null) as $detector) {
            self::assertInstanceOf(MeteredDetector::class, $detector);
        }
    }

    public function testTheHttpWrapperPassesRequestsThrough(): void
    {
        $inner = RecordedRemoteHttp::answers(new RemoteResponse(200, '{"ok":1}'));
        $http = new MeteredRemoteHttp($inner, ExternalSpend::GIPHY);

        self::assertSame('{"ok":1}', $http->get('https://api.example.test/a', ['X' => '1'], 2.0)->body);
        self::assertSame(200, $http->postJson('https://api.example.test/b', [], ['q' => 'x'], 2.0)->status);
        self::assertSame(200, $http->postForm('https://api.example.test/c', ['a' => 'b'], 2.0)->status);
        self::assertSame(200, $http->request('PUT', 'https://api.example.test/d', [], null, 2.0, true)->status);
        self::assertSame(
            ['https://api.example.test/a', 'https://api.example.test/b', 'https://api.example.test/c'],
            array_slice(array_column($inner->requests, 'url'), 0, 3)
        );
        self::assertSame(['X' => '1'], $inner->requests[0]['headers']);
    }

    public function testTheAiClientWrapperPassesRequestsAnswersAndFailuresThrough(): void
    {
        $request = new AiRequest('Judge "Hi"', 'instruction', ['type' => 'object'], 100, 5.0, ['model-a']);
        $inner = new FakeAiClient(new LlmReply('Comment Approved', 'model-a', 1, 2, 3, '', 'Acme AI'));
        $client = new MeteredAiClient($inner, ExternalSpend::MODERATION);

        self::assertSame(AiClient::READY, $client->state($request));
        self::assertSame('Acme AI', $client->generate($request)->provider);
        self::assertSame([$request], $inner->requests);
        self::assertSame([$request], $inner->asked);

        $failing = new MeteredAiClient(new FakeAiClient(new ModerationFailure('x: HTTP 500.')), 'moderation');
        try {
            $failing->generate($request);
            self::fail('No failure.');
        } catch (ModerationFailure $failure) {
            self::assertSame('x: HTTP 500.', $failure->getMessage());
        }

        $unavailable = new MeteredAiClient(new FakeAiClient(null, AiClient::NO_PROVIDER), 'moderation');
        self::assertSame(AiClient::NO_PROVIDER, $unavailable->state($request));
        $this->expectException(AiUnavailable::class);
        $unavailable->generate($request);
    }
}
