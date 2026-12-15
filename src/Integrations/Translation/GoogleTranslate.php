<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Translation;

use Quelora\Comments\Infrastructure\Http\Remote\RemoteFailure;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are logged, never output.

/**
 * Google Cloud Translation, Basic edition (v2), which the original's `translateService` called
 * (specs/services.md §22, specs/public-api.md §5.7): translation, and the language detection of its unused
 * `googleDetectLanguage` helper (§7), offered here as a detection provider too.
 *
 * Port changes: the key travels in the `X-Goog-Api-Key` header, which Google documents for every API that takes API
 * keys, instead of the `key` query parameter, so it never appears in a URL; the text is sent as `format: text`, so
 * Google does not read it as HTML; every request has a timeout (the original set none). The answer's `&amp; &quot;
 * &#39; &lt; &gt;` are decoded as in the original, in one pass, so `&amp;lt;` becomes `&lt;` and nothing more.
 * Failure messages carry the HTTP status and Google's error status (`PERMISSION_DENIED`), never the key or the text.
 */
final class GoogleTranslate implements TextTranslator, LanguageDetectionProvider
{
    /** The translation endpoint. */
    public const TRANSLATE_URL = 'https://translation.googleapis.com/language/translate/v2';

    /** The detection endpoint. */
    public const DETECT_URL = 'https://translation.googleapis.com/language/translate/v2/detect';

    /** The provider's name in the settings and in log lines. */
    public const NAME = 'Google Translate';

    /** The entities the original decoded, and their characters. */
    private const ENTITIES = ['&amp;' => '&', '&quot;' => '"', '&#39;' => "'", '&lt;' => '<', '&gt;' => '>'];

    /**
     * @param RemoteHttp $http    The transport.
     * @param float      $timeout Seconds to wait for an answer.
     */
    public function __construct(private RemoteHttp $http, private float $timeout)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function translate(string $text, string $target, string $key): string
    {
        $answer = $this->post(self::TRANSLATE_URL, ['q' => $text, 'target' => $target, 'format' => 'text'], $key);
        $translations = is_array($answer['data'] ?? null) ? ($answer['data']['translations'] ?? null) : null;
        $translated = is_array($translations) && is_array($translations[0] ?? null)
            ? ($translations[0]['translatedText'] ?? null)
            : null;
        if (!is_string($translated)) {
            throw new TranslationFailure(self::NAME . ': the answer has no translation.');
        }

        return strtr($translated, self::ENTITIES);
    }

    /**
     * {@inheritDoc}
     */
    public function detect(string $text, string $key): string
    {
        $answer = $this->post(self::DETECT_URL, ['q' => $text], $key);
        $detections = is_array($answer['data'] ?? null) ? ($answer['data']['detections'] ?? null) : null;
        $first = is_array($detections) && is_array($detections[0] ?? null) ? ($detections[0][0] ?? null) : null;
        $language = is_array($first) ? ($first['language'] ?? null) : null;
        if (!is_string($language)) {
            throw new TranslationFailure(self::NAME . ': the answer has no detection.');
        }

        return $language;
    }

    /**
     * The decoded answer of a successful request.
     *
     * @param array<string, string> $body
     * @return array<mixed>
     * @throws TranslationFailure
     */
    private function post(string $url, array $body, string $key): array
    {
        try {
            $response = $this->http->postJson($url, ['X-Goog-Api-Key' => $key], $body, $this->timeout);
        } catch (RemoteFailure $failure) {
            throw new TranslationFailure(self::NAME . ': ' . str_replace($key, '***', $failure->getMessage()));
        }
        $answer = $response->json();
        if (!$response->successful()) {
            $status = self::status($answer);
            throw new TranslationFailure(sprintf('%s: HTTP %d%s.', self::NAME, $response->status, $status));
        }
        if (null === $answer) {
            throw new TranslationFailure(self::NAME . ': the answer is not JSON.');
        }

        return $answer;
    }

    /**
     * Google's error status (`error.status`, such as `PERMISSION_DENIED`) in parentheses, when the answer has one.
     *
     * @param array<mixed>|null $answer
     */
    private static function status(?array $answer): string
    {
        $error = $answer['error'] ?? null;
        $status = is_array($error) ? ($error['status'] ?? null) : null;

        return is_string($status) && 1 === preg_match('/^[A-Z_]{1,64}$/', $status) ? " ({$status})" : '';
    }
}
