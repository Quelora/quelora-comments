<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\Translation;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Integrations\Translation\DetectLanguage;
use Quelora\Comments\Integrations\Translation\TranslationFailure;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * The Detect Language API v3 (specs/services.md §7) with recorded answers (tests/fixtures/translation/).
 */
final class DetectLanguageTest extends TestCase
{
    private const KEY = 'synthetic-detectlanguage-key-0001';

    public function testTheBestCandidateIsTheLanguage(): void
    {
        $http = RecordedRemoteHttp::translation('detectlanguage.json');

        $language = (new DetectLanguage($http, 3.0))->detect('Un texte synthétique', self::KEY);

        $this->assertSame('fr', $language);
        $this->assertSame(
            [
                'url' => 'https://ws.detectlanguage.com/v3/detect',
                'headers' => ['Authorization' => 'Bearer ' . self::KEY],
                'body' => ['q' => 'Un texte synthétique'],
                'timeout' => 3.0,
            ],
            $http->requests[0]
        );
    }

    public function testACodeIsReturnedAsGiven(): void
    {
        $http = RecordedRemoteHttp::translation('detectlanguage-region.json');

        $this->assertSame('zh-Hant', (new DetectLanguage($http, 3.0))->detect('x', self::KEY));
    }

    public function testNoCandidateIsAnUnknownLanguage(): void
    {
        $http = RecordedRemoteHttp::translation('detectlanguage-empty.json');

        $this->assertSame('un', (new DetectLanguage($http, 3.0))->detect('???', self::KEY));
    }

    /**
     * @return iterable<string, array{RecordedRemoteHttp, string}>
     */
    public static function failures(): iterable
    {
        yield 'invalid key' => [
            RecordedRemoteHttp::translation('detectlanguage-error-401.json', 401),
            'Detect Language API: HTTP 401.',
        ];
        yield 'not JSON' => [
            RecordedRemoteHttp::translation('proxy-error.html'),
            'Detect Language API: the answer has no detection.',
        ];
        yield 'the v0.2 shape' => [
            RecordedRemoteHttp::translation('detectlanguage-v02.json'),
            'Detect Language API: the answer has no detection.',
        ];
        yield 'timeout' => [
            RecordedRemoteHttp::failing(
                'http_request_failed: cURL error 28: Operation timed out after 3000 milliseconds'
            ),
            'Detect Language API: http_request_failed: cURL error 28: Operation timed out after 3000 milliseconds',
        ];
    }

    /**
     * @dataProvider failures
     */
    public function testAFailureNamesItWithoutTheKeyOrText(RecordedRemoteHttp $http, string $message): void
    {
        try {
            (new DetectLanguage($http, 3.0))->detect('Private words', self::KEY);
            $this->fail('A failure was expected.');
        } catch (TranslationFailure $failure) {
            $this->assertSame($message, $failure->getMessage());
        }
    }
}
