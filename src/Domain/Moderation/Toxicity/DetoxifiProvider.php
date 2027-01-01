<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Toxicity;

use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteFailure;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are logged, never output.

/**
 * A Detoxify scoring service (`DetoxifiToxicityProvider`, specs/services.md §5.5; the original spells it
 * "Detoxifi"): `POST {url}` with `{text, language}` and, when a key is set, `Authorization: Bearer {apiKey}`. The
 * answer is already the normalized flat object.
 *
 * Where the original answered all zeros (an HTTP or network error), this provider throws ModerationFailure, so that
 * its callers can tell a failure from a clean text: the comment pipeline still accepts the comment (fail open), the
 * settings test reports the failure. An answer that is not a JSON object fails too. Missing or non-numeric metrics
 * are 0, as in the original. Failure messages never contain the key, the URL or the text.
 */
final class DetoxifiProvider implements ToxicityProvider
{
    /** The endpoint when the configuration sets none, as in the original. */
    public const DEFAULT_URL = 'http://localhost:8000/moderate';

    /**
     * @param RemoteHttp $http    The transport.
     * @param float      $timeout Seconds to wait for an answer (the original set none).
     */
    public function __construct(private RemoteHttp $http, private float $timeout)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function scores(string $text, string $language, array $credentials): array
    {
        $key = is_string($credentials['apiKey'] ?? null) ? $credentials['apiKey'] : '';
        $url = is_string($credentials['url'] ?? null) && '' !== $credentials['url']
            ? $credentials['url']
            : self::DEFAULT_URL;
        $headers = '' === $key ? [] : ['Authorization' => 'Bearer ' . $key];

        try {
            $response = $this->http->postJson(
                $url,
                $headers,
                ['text' => $text, 'language' => $language],
                $this->timeout
            );
        } catch (RemoteFailure $failure) {
            $message = '' === $key ? $failure->getMessage() : str_replace($key, '***', $failure->getMessage());
            throw new ModerationFailure('Detoxifi: ' . $message);
        }
        if (!$response->successful()) {
            throw new ModerationFailure(sprintf('Detoxifi: HTTP %d.', $response->status));
        }
        $values = $response->json();
        // A JSON list is no score object; `{}` decodes like `[]` and gives zeros, as in the original.
        if (null === $values || ([] !== $values && array_keys($values) === range(0, count($values) - 1))) {
            throw new ModerationFailure('Detoxifi: the answer is not a JSON object.');
        }

        return ProviderScores::normalize($values);
    }
}
