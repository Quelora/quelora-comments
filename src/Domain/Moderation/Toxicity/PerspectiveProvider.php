<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Toxicity;

use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteFailure;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;
use stdClass;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are logged, never output.

/**
 * Google's Perspective API (`PerspectiveToxicityProvider`, specs/services.md §5.4): `POST {url}` with the six
 * attributes, mapped back to the normalized metrics (`PROFANITY` is `obscene`). The key travels in the
 * `x-goog-api-key` header, which Google's APIs accept as they accept `?key=`, instead of the original's query string,
 * so it stays out of URLs and the logs that record them (finding S-13, decision D132); a custom URL gets it the same
 * way.
 *
 * Where the original answered all zeros (no API key, an HTTP or network error, an answer without
 * `attributeScores`), this provider throws ModerationFailure instead, so that its callers can tell a failure from a
 * clean text: the comment pipeline still accepts the comment (fail open), the settings test reports the failure.
 * Failure messages never contain the key, the URL or the text.
 */
final class PerspectiveProvider implements ToxicityProvider
{
    /** The endpoint when the configuration sets none. */
    public const DEFAULT_URL = 'https://commentanalyzer.googleapis.com/v1alpha1/comments:analyze';

    /** Perspective attribute of each normalized metric, in the order of ToxicityAnalysis::METRICS. */
    private const ATTRIBUTES = [
        'toxicity' => 'TOXICITY',
        'severe_toxicity' => 'SEVERE_TOXICITY',
        'obscene' => 'PROFANITY',
        'threat' => 'THREAT',
        'insult' => 'INSULT',
        'identity_attack' => 'IDENTITY_ATTACK',
    ];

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
        if ('' === $key) {
            throw new ModerationFailure('Perspective: no API key is set.');
        }
        $url = is_string($credentials['url'] ?? null) && '' !== $credentials['url']
            ? $credentials['url']
            : self::DEFAULT_URL;
        $attributes = [];
        foreach (self::ATTRIBUTES as $attribute) {
            $attributes[$attribute] = new stdClass();
        }
        $body = [
            'comment' => ['text' => $text],
            'languages' => self::languages($credentials['languages'] ?? null, $language),
            'requestedAttributes' => $attributes,
            // `doNotStore` when the configuration defines it, else true; a value that is not a boolean keeps true.
            'doNotStore' => is_bool($credentials['doNotStore'] ?? null) ? $credentials['doNotStore'] : true,
        ];
        try {
            $response = $this->http->postJson($url, ['x-goog-api-key' => $key], $body, $this->timeout);
        } catch (RemoteFailure $failure) {
            $message = str_replace([$key, rawurlencode($key)], '***', $failure->getMessage());
            throw new ModerationFailure('Perspective: ' . $message);
        }
        if (!$response->successful()) {
            throw new ModerationFailure(sprintf('Perspective: HTTP %d.', $response->status));
        }
        $answer = $response->json();
        $attributeScores = null === $answer ? null : ($answer['attributeScores'] ?? null);
        if (!is_array($attributeScores)) {
            throw new ModerationFailure('Perspective: the answer has no attributeScores.');
        }
        $values = [];
        foreach (self::ATTRIBUTES as $metric => $attribute) {
            $summary = $attributeScores[$attribute]['summaryScore'] ?? null;
            $values[$metric] = is_array($summary) ? ($summary['value'] ?? null) : null;
        }

        return ProviderScores::normalize($values);
    }

    /**
     * The configured languages when they are a non-empty list, else the text's language.
     *
     * @return list<mixed>
     */
    private static function languages(mixed $configured, string $language): array
    {
        if (is_array($configured) && [] !== $configured) {
            return array_values($configured);
        }

        return [$language];
    }
}
