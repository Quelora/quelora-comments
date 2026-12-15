<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\WebPush;

/**
 * What became of one push message sent to one subscription.
 *
 * @immutable
 */
final class PushOutcome
{
    /** The push service accepted the message (2xx). */
    public const SENT = 'sent';

    /** The subscription no longer exists (404, 410) or its endpoint is not one the site calls: remove it. */
    public const GONE = 'gone';

    /** Try again later: too many requests (429), a server error (5xx) or no answer. */
    public const RETRY = 'retry';

    /** Refused for good (another 4xx, such as a payload too large or a key the service refuses). */
    public const FAILED = 'failed';

    /**
     * @param string   $kind         One of the constants.
     * @param int      $status       The HTTP status; 0 without an answer.
     * @param int|null $retryAfterMs For RETRY, the wait the service asked for (`Retry-After`), if any.
     */
    public function __construct(public string $kind, public int $status = 0, public ?int $retryAfterMs = null)
    {
    }
}
