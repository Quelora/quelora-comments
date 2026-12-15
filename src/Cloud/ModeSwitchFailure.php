<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud;

use Quelora\Comments\Cloud\Http\CloudFailure;
use RuntimeException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are codes, never output as HTML.

/**
 * A mode switch that did not happen; the mode is unchanged.
 */
final class ModeSwitchFailure extends RuntimeException
{
    /** No saved connection. */
    public const NOT_CONNECTED = 'not_connected';

    /** The connection holds no widget secret that decrypts: no token could be signed. */
    public const WIDGET_SECRET_MISSING = 'widget_secret_missing';

    /** The connection does not know the cloud public API URL. */
    public const PUBLIC_API_UNKNOWN = 'public_api_unknown';

    /**
     * The cloud did not report the export and erasure of personal data (C6), which production requires (D98).
     */
    public const PRIVACY_UNAVAILABLE = 'privacy_unavailable';

    /**
     * The site's tenant in Quelora Cloud is suspended (decision D150): a site does not move to a cloud that serves
     * nothing. The same code as the admin adapter's error, so the Cloud tab says it with the same text.
     */
    public const TENANT_SUSPENDED = 'quelora_cloud_suspended';

    /** The cloud client's login and CORS values could not be set (no site key, or the cloud refused). */
    public const CLOUD_SETTINGS = 'cloud_settings';

    /**
     * @param string            $reason One of the constants.
     * @param CloudFailure|null $cloud  The cloud's failure, for CLOUD_SETTINGS.
     */
    public function __construct(public string $reason, public ?CloudFailure $cloud = null)
    {
        parent::__construct($reason . (null === $cloud ? '' : ': ' . $cloud->errorCode));
    }
}
