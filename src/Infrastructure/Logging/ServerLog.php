<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Logging;

use Closure;

/**
 * The server's error log, where the plugin reports what an administrator needs to know and no visitor may see: a
 * provider that failed, an unexpected exception, a database error. The one place the plugin calls error_log().
 *
 * Callers pass lines without personal data, keys or comment text (docs/conventions.md); each says what its lines
 * hold where it takes this writer.
 *
 * Lines are written only while `WP_DEBUG` is on, as WordPress itself logs; the filter `quelora_comments_log_errors`
 * (a boolean) turns them on or off whatever `WP_DEBUG` says.
 */
final class ServerLog
{
    /**
     * A writer of one line to the server's error log.
     *
     * @return Closure(string): void
     */
    public static function writer(): Closure
    {
        return static function (string $message): void {
            if (true !== apply_filters('quelora_comments_log_errors', defined('WP_DEBUG') && WP_DEBUG)) {
                return;
            }
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Only with WP_DEBUG or the filter.
            error_log($message);
        };
    }
}
