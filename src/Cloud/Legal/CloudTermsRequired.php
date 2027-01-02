<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Legal;

use RuntimeException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is a code, never output.

/**
 * An action that would send site data to Quelora Cloud while no administrator has accepted the current Terms of
 * Service and Privacy Policy (CloudTerms, decision D149); nothing was sent and nothing changed.
 */
final class CloudTermsRequired extends RuntimeException
{
    /** The code the admin routes answer and the Cloud tab and WP-CLI turn into a message. */
    public const CODE = 'quelora_cloud_terms_required';

    /** The English text of the routes' `error` and of WP-CLI. */
    public const MESSAGE = 'Accept the Quelora Cloud Terms of Service and Privacy Policy in '
        . 'Quelora → Comments → Cloud first: nothing is sent to Quelora Cloud before a site administrator accepts '
        . 'them.';

    public function __construct()
    {
        parent::__construct(self::CODE);
    }
}
