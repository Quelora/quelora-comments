<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Migration;

use RuntimeException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are codes, never output.

/**
 * A migration action that cannot be done now; nothing changed. `reason` is the code the Cloud tab and WP-CLI turn
 * into a message; `codes` lists the pre-flight blockers or the warnings that need an acknowledgement.
 */
final class MigrationRefused extends RuntimeException
{
    /** The action needs local mode (starting a migration). */
    public const NOT_LOCAL = 'not_local';

    /** The action needs a migration in progress (mode `migrating`). */
    public const NOT_MIGRATING = 'not_migrating';

    /** Switching back to local mode needs cloud mode. */
    public const NOT_CLOUD = 'not_cloud';

    /** The migration's export is not finished (hand-over). */
    public const EXPORT_MISSING = 'export_missing';

    /** The hand-over names another package than the migration's. */
    public const PACKAGE_MISMATCH = 'package_mismatch';

    /** The upload needs a connection to Quelora Cloud. */
    public const NOT_CONNECTED = 'not_connected';

    /** The upload signs with a site key, which the connection does not hold (an old connection string). */
    public const SITE_KEY_MISSING = 'site_key_missing';

    /** A job of the upload waits or runs. */
    public const UPLOAD_RUNNING = 'upload_running';

    /** The upload cannot be queued here (no job queue was built for this request). */
    public const UPLOAD_UNAVAILABLE = 'upload_unavailable';

    /** The manual hand-over is a development fallback (WP-CLI on a development site). */
    public const DEVELOPMENT_ONLY = 'development_only';

    /** An import from Quelora Cloud is writing the site's data (stage 5.8): wait for it to finish. */
    public const IMPORT_RUNNING = 'import_running';

    /** The switch's pre-flight found blockers (`codes`). */
    public const BLOCKED = 'blocked';

    /** The switch has warnings the request did not acknowledge (`codes`). */
    public const ACKNOWLEDGEMENT_NEEDED = 'acknowledgement_needed';

    /**
     * @param string       $reason One of the constants.
     * @param list<string> $codes  The blockers or the warnings.
     */
    public function __construct(public string $reason, public array $codes = [])
    {
        parent::__construct($reason . ([] === $codes ? '' : ': ' . implode(', ', $codes)));
    }
}
