<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation\Llm;

use Closure;
use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteFailure;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteResponse;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are logged, never output.

/**
 * The language model providers' requests: one JSON POST through the site's transport, retried at most once on a
 * 429 or a 5xx after RETRY_DELAY seconds, within the same time budget (specs/services.md §6.5). The original SDKs
 * retried up to three times with minutes of backoff; a comment cannot wait that long.
 *
 * Every failure becomes a ModerationFailure that names the provider and the HTTP status or the transport error, with
 * the key blanked out; the provider's own error text is not kept, since some services echo part of the key in it.
 */
final class LlmTransport
{
    /** Seconds between a refused attempt and the retry. */
    public const RETRY_DELAY = 0.5;

    /** @var Closure(float): void */
    private Closure $sleep;

    /** @var Closure(): float */
    private Closure $now;

    /**
     * @param RemoteHttp             $http  The transport.
     * @param Closure(float): void   $sleep Waits a number of seconds (usleep in production).
     * @param Closure(): float       $now   The time in seconds (microtime in production).
     */
    public function __construct(private RemoteHttp $http, Closure $sleep, Closure $now)
    {
        $this->sleep = $sleep;
        $this->now = $now;
    }

    /**
     * Sends the request and returns the decoded JSON answer of a 2xx response.
     *
     * @param string                $provider The provider's name, for the failure messages.
     * @param string                $url      The endpoint.
     * @param array<string, string> $headers  Request headers, the key's included.
     * @param array<mixed>          $body     The JSON body.
     * @param float                 $timeout  Seconds for the whole exchange, retry included.
     * @param string                $key      The key, blanked out of transport messages.
     * @return array<mixed>
     * @throws ModerationFailure When no 2xx JSON answer arrived.
     */
    public function post(
        string $provider,
        string $url,
        array $headers,
        array $body,
        float $timeout,
        string $key
    ): array {
        $started = ($this->now)();
        $response = $this->attempt($provider, $url, $headers, $body, $timeout, $key);
        if (self::retryable($response)) {
            $left = $timeout - (($this->now)() - $started) - self::RETRY_DELAY;
            if ($left >= LlmOptions::MIN_TIMEOUT) {
                ($this->sleep)(self::RETRY_DELAY);
                $response = $this->attempt($provider, $url, $headers, $body, $left, $key);
            }
        }
        if (!$response->successful()) {
            throw new ModerationFailure(sprintf('%s: HTTP %d.', $provider, $response->status));
        }
        $answer = $response->json();
        if (null === $answer) {
            throw new ModerationFailure($provider . ': the answer is not JSON.');
        }

        return $answer;
    }

    /**
     * One request.
     *
     * @param array<string, string> $headers
     * @param array<mixed>          $body
     * @throws ModerationFailure When no answer arrived.
     */
    private function attempt(
        string $provider,
        string $url,
        array $headers,
        array $body,
        float $timeout,
        string $key
    ): RemoteResponse {
        try {
            return $this->http->postJson($url, $headers, $body, $timeout);
        } catch (RemoteFailure $failure) {
            $message = '' === $key ? $failure->getMessage() : str_replace($key, '***', $failure->getMessage());
            throw new ModerationFailure($provider . ': ' . $message);
        }
    }

    /**
     * Whether the service asks to try again: rate limited or failing on its side.
     */
    private static function retryable(RemoteResponse $response): bool
    {
        return 429 === $response->status || $response->status >= 500;
    }
}
