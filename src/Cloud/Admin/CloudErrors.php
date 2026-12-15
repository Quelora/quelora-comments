<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Admin;

use Quelora\Comments\Cloud\Http\CloudFailure;

/**
 * The admin answer to a cloud call that failed (specs/cloud-mode.md §3.1 item 6):
 *
 * - the site key refused (401, or 403 with a `site_key_*` code) → 502 `quelora_cloud_auth`, in WordPress's error shape;
 * - the site's tenant suspended (403 `tenant_suspended`, decision D150) → 403 `quelora_cloud_suspended`, same shape;
 * - the site's tenant read-only (403 `tenant_read_only`, decision D154) → 403 `quelora_cloud_read_only`, same shape;
 * - 429, 5xx, a timeout, a TLS or DNS failure, a redirect, or a 2xx that is not JSON → 503
 *   `quelora_cloud_unavailable`, with the cloud's `Retry-After` when it sent one;
 * - any other 4xx → the cloud's status with `{"success": false, "error": "..."}`, the cloud's `error` or `message`.
 *
 * Nothing else of the cloud's answer is passed on (no URL, header or body).
 */
final class CloudErrors
{
    public const AUTH_MESSAGE = "The site's Quelora Cloud key was refused. Check it on the Cloud tab.";

    public const SUSPENDED_MESSAGE = 'Your Quelora Cloud account is suspended. Pay the outstanding balance in the '
        . 'portal, or export your data and return to local mode.';

    public const READ_ONLY_MESSAGE = 'Your Quelora Cloud account has no plan: it is read-only and takes no new '
        . 'comments or replies. Buy a plan in the portal, or export your data and return to local mode.';

    public const UNAVAILABLE_MESSAGE = 'Quelora Cloud is not available right now. Try again in a moment.';

    /** The text of a refusal whose body said nothing readable (an HTML page, for example). */
    public const REFUSED_MESSAGE = 'Quelora Cloud refused the request.';

    /**
     * The answer for a failure.
     */
    public static function answer(CloudFailure $failure): AdminAnswer
    {
        if (CloudFailure::AUTH === $failure->kind) {
            return self::wordPressError(502, CloudFailure::AUTH, self::AUTH_MESSAGE);
        }
        if (CloudFailure::SUSPENDED === $failure->kind) {
            return self::wordPressError(403, CloudFailure::SUSPENDED, self::SUSPENDED_MESSAGE);
        }
        if (CloudFailure::READ_ONLY === $failure->kind) {
            return self::wordPressError(403, CloudFailure::READ_ONLY, self::READ_ONLY_MESSAGE);
        }
        if (CloudFailure::UNAVAILABLE === $failure->kind) {
            $answer = self::wordPressError(503, CloudFailure::UNAVAILABLE, self::UNAVAILABLE_MESSAGE);

            return null === $failure->retryAfter ? $answer
                : new AdminAnswer(503, $answer->body, ['Retry-After' => (string) $failure->retryAfter]);
        }
        $status = $failure->status >= 400 && $failure->status < 500 ? $failure->status : 502;
        $message = '' === trim($failure->cloudMessage) ? self::REFUSED_MESSAGE : $failure->cloudMessage;

        return AdminAnswer::error($status, $message);
    }

    /**
     * `{"code": ..., "message": ..., "data": {"status": ...}}`, as WordPress answers its own errors.
     */
    private static function wordPressError(int $status, string $code, string $message): AdminAnswer
    {
        return new AdminAnswer($status, ['code' => $code, 'message' => $message, 'data' => ['status' => $status]]);
    }
}
