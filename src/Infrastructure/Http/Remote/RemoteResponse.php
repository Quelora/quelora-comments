<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Remote;

/**
 * An answer of a remote service: its status, its body and, where the caller asked for them, its headers.
 *
 * @immutable
 */
final class RemoteResponse
{
    /** @var array<string, string> */
    public array $headers;

    /**
     * @param int                   $status  The HTTP status.
     * @param string                $body    The body as received.
     * @param array<string, string> $headers Response headers; names are lower-cased here.
     */
    public function __construct(public int $status, public string $body, array $headers = [])
    {
        $this->headers = array_change_key_case($headers, CASE_LOWER);
    }

    /**
     * A response header's value, or null when it is absent. The name is case-insensitive.
     */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * Whether the status is 2xx.
     */
    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * The body decoded as a JSON object or array; null when it is not one.
     *
     * @return array<mixed>|null
     */
    public function json(): ?array
    {
        $decoded = json_decode($this->body, true);

        return is_array($decoded) ? $decoded : null;
    }
}
