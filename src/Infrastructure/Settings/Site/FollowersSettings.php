<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site;

/**
 * The `followers` module, a plugin addition to the cloud's `config` tree (decision D89): the administrator's switch
 * "Members can follow each other" (Settings → General). On by default.
 *
 * While it is off, follow requests and follows are refused, the follow lists and flags read as empty, the feed shows
 * no activity of followed members and a `followers` activity setting hides the activity from everyone; the stored
 * relations are kept, and come back when the switch is turned on again (`docs/widget-dead-actions.md` §8, decision 8).
 */
final class FollowersSettings extends ModuleSection
{
    /**
     * Whether members can follow each other. Only a stored `false` turns it off: a value of another type, written
     * around the validators, falls back to the default.
     */
    public function enabled(): bool
    {
        return $this->flag(['enabled'], true);
    }
}
