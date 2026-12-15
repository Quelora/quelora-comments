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
 * Detect Language API (detectlanguage.com), the provider of the original's `languageService` (specs/services.md §7):
 * `POST` with `{"q": text}` and `Authorization: Bearer {key}`.
 *
 * Port change: the current version of the API, v3, whose answer is the list of candidates, best first
 * (`[{"language": "en", "score": 0.91}]`); the original read v0.2's `data.detections[0].language`. Every request has
 * a timeout (the original set none). Failure messages carry the HTTP status, never the key or the text.
 */
final class DetectLanguage implements LanguageDetectionProvider
{
    /** The detection endpoint. */
    public const URL = 'https://ws.detectlanguage.com/v3/detect';

    /** The provider's name in the settings and in log lines. */
    public const NAME = 'Detect Language API';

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
    public function detect(string $text, string $key): string
    {
        try {
            $response = $this->http->postJson(
                self::URL,
                ['Authorization' => 'Bearer ' . $key],
                ['q' => $text],
                $this->timeout
            );
        } catch (RemoteFailure $failure) {
            throw new TranslationFailure(self::NAME . ': ' . str_replace($key, '***', $failure->getMessage()));
        }
        if (!$response->successful()) {
            throw new TranslationFailure(sprintf('%s: HTTP %d.', self::NAME, $response->status));
        }
        $answer = $response->json();
        if ([] === $answer) {
            // No candidate: the text has no recognizable language, which is an answer, not a failure.
            return LanguageCode::UNKNOWN;
        }
        $first = is_array($answer) && is_array($answer[0] ?? null) ? $answer[0] : null;
        $language = is_array($first) ? ($first['language'] ?? null) : null;
        if (!is_string($language)) {
            throw new TranslationFailure(self::NAME . ': the answer has no detection.');
        }

        return $language;
    }
}
