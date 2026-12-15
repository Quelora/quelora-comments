<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\Translation;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Integrations\Translation\GoogleTranslate;
use Quelora\Comments\Integrations\Translation\TranslationFailure;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * Google Cloud Translation v2 (specs/services.md §22, §7) with recorded answers (tests/fixtures/translation/): the
 * request, the key kept out of the URL, the decoded answer and every failure.
 */
final class GoogleTranslateTest extends TestCase
{
    private const KEY = 'synthetic-google-key-0001';

    public function testATranslationIsAskedWithTheKeyInAHeader(): void
    {
        $http = RecordedRemoteHttp::translation('google-translate.json');

        $text = (new GoogleTranslate($http, 5.0))->translate('A synthetic comment.', 'es', self::KEY);

        $this->assertSame('Un comentario sintético sobre el artículo.', $text);
        $this->assertCount(1, $http->requests);
        $request = $http->requests[0];
        $this->assertSame('https://translation.googleapis.com/language/translate/v2', $request['url']);
        $this->assertSame(['X-Goog-Api-Key' => self::KEY], $request['headers']);
        $this->assertSame(['q' => 'A synthetic comment.', 'target' => 'es', 'format' => 'text'], $request['body']);
        $this->assertSame(5.0, $request['timeout']);
    }

    public function testTheOriginalsEntitiesAreDecodedOnce(): void
    {
        $http = RecordedRemoteHttp::translation('google-translate-entities.json');

        $text = (new GoogleTranslate($http, 5.0))->translate('Synthetic', 'es', self::KEY);

        $this->assertSame('"Tom & Jerry" <b>no es</b> HTML, l\'arte &lt; nada', $text);
    }

    public function testADetectionIsReadFromTheFirstCandidate(): void
    {
        $http = RecordedRemoteHttp::translation('google-detect.json');

        $language = (new GoogleTranslate($http, 3.0))->detect('Un texto sintético', self::KEY);

        $this->assertSame('es', $language);
        $this->assertSame('https://translation.googleapis.com/language/translate/v2/detect', $http->requests[0]['url']);
        $this->assertSame(['X-Goog-Api-Key' => self::KEY], $http->requests[0]['headers']);
        $this->assertSame(['q' => 'Un texto sintético'], $http->requests[0]['body']);
        $this->assertSame(3.0, $http->requests[0]['timeout']);
    }

    /**
     * @return iterable<string, array{RecordedRemoteHttp, string}>
     */
    public static function failures(): iterable
    {
        yield 'invalid key' => [
            RecordedRemoteHttp::translation('google-error-400.json', 400),
            'Google Translate: HTTP 400 (INVALID_ARGUMENT).',
        ];
        yield 'API disabled' => [
            RecordedRemoteHttp::translation('google-error-403.json', 403),
            'Google Translate: HTTP 403 (PERMISSION_DENIED).',
        ];
        yield 'proxy error' => [
            RecordedRemoteHttp::translation('proxy-error.html', 502),
            'Google Translate: HTTP 502.',
        ];
        yield 'not JSON' => [
            RecordedRemoteHttp::translation('proxy-error.html'),
            'Google Translate: the answer is not JSON.',
        ];
        yield 'no translation' => [
            RecordedRemoteHttp::translation('google-translate-empty.json'),
            'Google Translate: the answer has no translation.',
        ];
        yield 'a detection answer' => [
            RecordedRemoteHttp::translation('google-detect.json'),
            'Google Translate: the answer has no translation.',
        ];
        yield 'timeout' => [
            RecordedRemoteHttp::failing(
                'http_request_failed: cURL error 28: Operation timed out after 5000 milliseconds for key '
                . self::KEY
            ),
            'Google Translate: http_request_failed: cURL error 28: Operation timed out after 5000 milliseconds for '
            . 'key ***',
        ];
    }

    /**
     * @dataProvider failures
     */
    public function testAFailedTranslationNamesTheFailureWithoutTheKey(RecordedRemoteHttp $http, string $message): void
    {
        try {
            (new GoogleTranslate($http, 5.0))->translate('Private words', 'es', self::KEY);
            $this->fail('A failure was expected.');
        } catch (TranslationFailure $failure) {
            $this->assertSame($message, $failure->getMessage());
            $this->assertStringNotContainsString('Private words', $failure->getMessage());
        }
    }

    public function testADetectionWithoutACandidateFails(): void
    {
        $this->expectException(TranslationFailure::class);
        $this->expectExceptionMessage('Google Translate: the answer has no detection.');

        (new GoogleTranslate(RecordedRemoteHttp::translation('google-translate.json'), 3.0))->detect('x', self::KEY);
    }

    public function testAFailedDetectionNamesTheStatus(): void
    {
        $this->expectException(TranslationFailure::class);
        $this->expectExceptionMessage('Google Translate: HTTP 400 (INVALID_ARGUMENT).');

        (new GoogleTranslate(RecordedRemoteHttp::translation('google-error-400.json', 400), 3.0))
            ->detect('x', self::KEY);
    }
}
