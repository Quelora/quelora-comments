<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Availability;

use RuntimeException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is a code, never output.

/**
 * A connection asked for while Quelora Cloud takes no new site (CloudAvailability, decision D165); nothing was sent
 * to the cloud and nothing changed.
 */
final class CloudClosed extends RuntimeException
{
    /** The code the admin routes answer and the Cloud tab and WP-CLI turn into a message. */
    public const CODE = 'quelora_cloud_closed';

    /** The English text of the routes' `error` and of WP-CLI. */
    public const MESSAGE = 'Quelora Cloud is not available for new sites yet. Everything keeps working on this site.';

    public function __construct()
    {
        parent::__construct(self::CODE);
    }
}
