<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings;

/**
 * Whether the site is configured, which decides whether the admin app opens the setup wizard first
 * (specs/admin-ui-porting.md T19, `tab=setup`).
 *
 * A site is configured unless it waits for its first run of the wizard: the option `quelora_comments_setup_pending`
 * is added when the plugin creates the schema of a site that never had it (a new installation, or a new site of a
 * network), and deleted when the wizard saves (S3). A site set up before the wizard existed never gets the option,
 * so an upgrade never sends its administrators to the wizard, whether or not they ever saved the settings: the
 * defaults they run on are a working setup (decision D17).
 *
 * Deriving the state from the stored settings instead would send such sites to the wizard, since `quelora_settings`
 * exists only after a save.
 */
final class SetupState
{
    /**
     * @param OptionStore $options Where the marker is kept.
     */
    public function __construct(private OptionStore $options)
    {
    }

    /**
     * Whether the site has been set up (or predates the wizard).
     */
    public function isConfigured(): bool
    {
        return !$this->options->has(OptionNames::SETUP_PENDING);
    }

    /**
     * Marks a new site as waiting for the wizard.
     */
    public function markPending(): void
    {
        $this->options->set(OptionNames::SETUP_PENDING, '1', false);
    }

    /**
     * Records that the wizard saved.
     */
    public function complete(): void
    {
        if ($this->options->has(OptionNames::SETUP_PENDING)) {
            $this->options->delete(OptionNames::SETUP_PENDING);
        }
    }
}
