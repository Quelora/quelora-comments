<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Contract\Harness;

use InvalidArgumentException;
use stdClass;

/**
 * One golden fixture: the request template and the normalized response recorded from the original stack.
 *
 * Format: specs/original-stack.md §5.2. Request values may contain `{{VARIABLE}}` placeholders, filled per test.
 */
final class Fixture
{
    /**
     * @param string             $case             Case name, e.g. "public/comments/create".
     * @param string             $api              "public" or "admin".
     * @param string             $method           HTTP method.
     * @param string             $path             Route path template, relative to the API base.
     * @param stdClass|null      $query            Query parameters template.
     * @param string             $auth             "none", "user" or "admin".
     * @param mixed              $body             Request body template (decoded JSON), or null.
     * @param int                $status           Recorded status code.
     * @param string             $envelope         Recorded envelope type ("plain" or "compressed").
     * @param mixed              $responseBody     Recorded body, expanded and normalized.
     */
    private function __construct(
        public string $case,
        public string $api,
        public string $method,
        public string $path,
        public ?stdClass $query,
        public string $auth,
        public mixed $body,
        public int $status,
        public string $envelope,
        public mixed $responseBody
    ) {
    }

    /**
     * Reads and validates a fixture file.
     *
     * @throws InvalidArgumentException When the file is missing or malformed.
     */
    public static function fromFile(string $file): self
    {
        $json = is_readable($file) ? file_get_contents($file) : false;
        if (false === $json) {
            throw new InvalidArgumentException(sprintf('Fixture not found: %s', $file));
        }
        $data = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        if (
            !$data instanceof stdClass
            || !isset($data->case, $data->request, $data->response)
            || !$data->request instanceof stdClass
            || !$data->response instanceof stdClass
        ) {
            throw new InvalidArgumentException(sprintf('Fixture %s lacks case, request or response.', $file));
        }
        $request = $data->request;
        $response = $data->response;
        if (
            !is_string($request->method ?? null)
            || !is_string($request->path ?? null)
            || !is_int($response->status ?? null)
        ) {
            throw new InvalidArgumentException(
                sprintf('Fixture %s lacks request.method, request.path or response.status.', $file)
            );
        }

        return new self(
            (string) $data->case,
            (string) ($request->api ?? 'public'),
            strtoupper($request->method),
            $request->path,
            ($request->query ?? null) instanceof stdClass ? $request->query : null,
            (string) ($request->auth ?? 'none'),
            $request->body ?? null,
            $response->status,
            (string) ($response->envelope ?? Envelope::PLAIN),
            property_exists($response, 'body') ? $response->body : null
        );
    }

    /**
     * Replaces `{{NAME}}` placeholders in a template value.
     *
     * @param array<string, string> $variables
     * @throws InvalidArgumentException When a placeholder has no value.
     */
    public static function fill(mixed $template, array $variables): mixed
    {
        if (is_string($template)) {
            return (string) preg_replace_callback(
                '/\{\{(\w+)\}\}/',
                static function (array $match) use ($variables): string {
                    if (!array_key_exists($match[1], $variables)) {
                        throw new InvalidArgumentException(sprintf('Unresolved variable {{%s}}', $match[1]));
                    }
                    return $variables[$match[1]];
                },
                $template
            );
        }
        if (is_array($template)) {
            return array_map(static fn (mixed $item): mixed => self::fill($item, $variables), $template);
        }
        if ($template instanceof stdClass) {
            $result = new stdClass();
            foreach (get_object_vars($template) as $key => $value) {
                $result->{$key} = self::fill($value, $variables);
            }
            return $result;
        }

        return $template;
    }
}
