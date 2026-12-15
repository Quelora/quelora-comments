<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Migration;

use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * Keeps the migration's record in the option `quelora_comments_cloud_migration`, not autoloaded: only the Cloud tab's
 * routes and WP-CLI read it, never a page view.
 */
final class MigrationStore
{
    public function __construct(private OptionStore $options)
    {
    }

    /**
     * The record, or null.
     */
    public function load(): ?MigrationState
    {
        $this->options->forget(OptionNames::CLOUD_MIGRATION);

        return MigrationState::fromArray($this->options->get(OptionNames::CLOUD_MIGRATION));
    }

    /**
     * Saves the record.
     */
    public function save(MigrationState $state): void
    {
        $this->options->set(OptionNames::CLOUD_MIGRATION, $state->toArray(), false);
    }

    /**
     * Forgets the record.
     */
    public function clear(): void
    {
        $this->options->delete(OptionNames::CLOUD_MIGRATION);
    }
}
