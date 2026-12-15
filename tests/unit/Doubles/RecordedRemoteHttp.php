<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Quelora\Comments\Infrastructure\Http\Remote\RemoteFailure;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteResponse;

/**
 * A transport that replays recorded answers (fixtures of tests/fixtures/toxicity/, tests/fixtures/llm/,
 * tests/fixtures/captcha/, tests/fixtures/giphy/ and tests/fixtures/translation/) or transport failures, in order,
 * the last one for every further request, and records the requests (a form's fields are its body, with no headers;
 * a GET has an empty body). Nothing reaches the network.
 */
final class RecordedRemoteHttp implements RemoteHttp
{
    /** @var list<array{url: string, headers: array<string, string>, body: array<mixed>, timeout: float}> */
    public array $requests = [];

    /**
     * @param list<RemoteResponse|string> $answers Responses, or the messages of transport failures.
     */
    private function __construct(private array $answers)
    {
    }

    /**
     * Answers a toxicity fixture's body with a status.
     */
    public static function fixture(string $name, int $status = 200): self
    {
        return new self([new RemoteResponse($status, self::read('toxicity/' . $name))]);
    }

    /**
     * Answers a language model fixture's body with a status.
     */
    public static function llm(string $name, int $status = 200): self
    {
        return new self([new RemoteResponse($status, self::read('llm/' . $name))]);
    }

    /**
     * Answers a captcha provider fixture's body with a status.
     */
    public static function captcha(string $name, int $status = 200): self
    {
        return new self([new RemoteResponse($status, self::read('captcha/' . $name))]);
    }

    /**
     * Answers a Giphy fixture's body with a status.
     */
    public static function giphy(string $name, int $status = 200): self
    {
        return new self([new RemoteResponse($status, self::read('giphy/' . $name))]);
    }

    /**
     * Answers a translation or language detection fixture's body with a status.
     */
    public static function translation(string $name, int $status = 200): self
    {
        return new self([new RemoteResponse($status, self::read('translation/' . $name))]);
    }

    /**
     * Answers a body given inline.
     */
    public static function body(string $body, int $status = 200): self
    {
        return new self([new RemoteResponse($status, $body)]);
    }

    /**
     * Answers these responses or transport failures (messages), in order, the last one for every further request.
     */
    public static function answers(RemoteResponse|string ...$answers): self
    {
        return new self(array_values($answers));
    }

    /**
     * Answers no response: the transport fails with this message (a timeout, a refused connection).
     */
    public static function failing(string $message): self
    {
        return new self([$message]);
    }

    /**
     * This transport's answers, then another's.
     */
    public function then(self $next): self
    {
        return new self([...$this->answers, ...$next->answers]);
    }

    /**
     * {@inheritDoc}
     */
    public function postJson(string $url, array $headers, array $body, float $timeout): RemoteResponse
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $body, 'timeout' => $timeout];

        return $this->next();
    }

    /**
     * {@inheritDoc}
     */
    public function postForm(string $url, array $fields, float $timeout): RemoteResponse
    {
        $this->requests[] = ['url' => $url, 'headers' => [], 'body' => $fields, 'timeout' => $timeout];

        return $this->next();
    }

    /**
     * {@inheritDoc}
     */
    public function get(string $url, array $headers, float $timeout): RemoteResponse
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => [], 'timeout' => $timeout];

        return $this->next();
    }

    /**
     * {@inheritDoc}
     */
    public function request(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        float $timeout,
        bool $publicOnly
    ): RemoteResponse {
        $decoded = null === $body ? [] : json_decode($body, true);
        $this->requests[] = [
            'url' => $url,
            'headers' => $headers,
            'body' => is_array($decoded) ? $decoded : [],
            'timeout' => $timeout,
        ];

        return $this->next();
    }

    /**
     * The answer to the request just recorded.
     *
     * @throws RemoteFailure When the answer is a transport failure.
     */
    private function next(): RemoteResponse
    {
        $answer = $this->answers[min(count($this->requests), count($this->answers)) - 1];
        if (is_string($answer)) {
            throw new RemoteFailure($answer);
        }

        return $answer;
    }

    /**
     * A fixture's content.
     */
    private static function read(string $path): string
    {
        $body = file_get_contents(dirname(__DIR__, 2) . '/fixtures/' . $path);
        if (false === $body) {
            throw new \RuntimeException('Missing fixture ' . $path);
        }

        return $body;
    }
}
