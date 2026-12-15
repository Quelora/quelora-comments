<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Admin;

/**
 * The adapter's answer to an admin API request: status, JSON body and the headers to add.
 *
 * @immutable
 */
final class AdminAnswer
{
    /**
     * @param int                   $status  The HTTP status.
     * @param mixed                 $body    The body, plain JSON values (arrays, stdClass, scalars).
     * @param array<string, string> $headers Headers to add (`Retry-After`).
     */
    public function __construct(public int $status, public mixed $body, public array $headers = [])
    {
    }

    /**
     * A handled error of the admin API, `{"success": false, "error": "..."}` (specs/admin-api.md §0.6).
     */
    public static function error(int $status, string $error): self
    {
        return new self($status, ['success' => false, 'error' => $error]);
    }

    /**
     * A handled error of the routes whose original answered `{"message": "..."}`: both keys (§0.6).
     */
    public static function message(int $status, string $message): self
    {
        return new self($status, ['success' => false, 'error' => $message, 'message' => $message]);
    }
}
