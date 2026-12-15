<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Admin;

use Quelora\Comments\Cloud\Http\CloudClient;
use Quelora\Comments\Cloud\Http\CloudFailure;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are codes, never output.

/**
 * Sets what the cloud client needs for this site's widget (specs/cloud-mode.md §3.4 item 4): the external-session
 * login values (`queloraSession: false` and the WordPress login, logout and registration screens) and the site's
 * origin among the CORS origins. Run by the connect step (§4.4) and the mode switch (§6.5), through the S2
 * read-merge-write with an empty form, so every other setting of the cloud client stays as it is.
 */
final class CloudLoginSetup
{
    /**
     * @param AdminSite $site WordPress's side: the URLs and the site's origin.
     */
    public function __construct(private AdminSite $site)
    {
    }

    /**
     * Writes the values to the client of the connection.
     *
     * @throws CloudFailure When the connection cannot sign as the site (no site key: AUTH `site_key_missing`, before
     *                      any call), or the cloud did not accept the save.
     */
    public function apply(CloudClient $client): void
    {
        if (!$client->canSignAsSite()) {
            throw new CloudFailure(CloudFailure::AUTH, 'site_key_missing');
        }
        $settings = new CloudSettings($client, $this->site);
        $settings->write($settings->stored()['description'], [], null);
    }
}
