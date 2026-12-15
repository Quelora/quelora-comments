<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Http;

/**
 * A successful cloud answer: its status and its body as plain JSON, the dictionary compression already expanded.
 *
 * @immutable
 */
final class CloudAnswer
{
    /**
     * @param int          $status The HTTP status (2xx).
     * @param array<mixed> $body   The decoded body; `[]` for an empty one.
     */
    public function __construct(public int $status, public array $body)
    {
    }
}
