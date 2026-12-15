<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Follows;

use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;

/**
 * The administrator's "Members can follow each other" switch (decision D89, `followers.enabled` of the site
 * settings), read on each question so a change applies to the next request.
 */
final class FollowingSwitch
{
    /**
     * @param SiteSettingsStore $settings The site configuration.
     */
    public function __construct(private SiteSettingsStore $settings)
    {
    }

    /**
     * Whether members can follow each other.
     */
    public function enabled(): bool
    {
        return $this->settings->load()->followers()->enabled();
    }
}
