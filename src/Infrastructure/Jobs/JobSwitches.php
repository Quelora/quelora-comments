<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Jobs;

use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * Whether each job of the jobs screen runs on its own (specs/admin-api.md J1 `enabled`, J3), in the
 * `quelora_comments_jobs` option. A job is on unless switched off; switching it back on removes its entry, so the
 * option holds only what differs from the default. Running a job by hand (J4) works either way.
 */
final class JobSwitches
{
    /**
     * @param OptionStore $options The site's options.
     */
    public function __construct(private OptionStore $options)
    {
    }

    /**
     * Whether the job runs on its own.
     *
     * @param string $key A key of JobCatalog.
     */
    public function isEnabled(string $key): bool
    {
        $stored = $this->stored()[$key] ?? null;

        return !is_array($stored) || false !== ($stored['enabled'] ?? true);
    }

    /**
     * Switches the job on or off.
     *
     * @param string $key A key of JobCatalog.
     */
    public function setEnabled(string $key, bool $enabled): void
    {
        $stored = $this->stored();
        if ($enabled) {
            unset($stored[$key]);
        } else {
            $stored[$key] = ['enabled' => false];
        }
        $this->options->set(OptionNames::JOBS, $stored, true);
    }

    /**
     * The stored switches; anything else than an object of objects counts as none.
     *
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        $stored = $this->options->get(OptionNames::JOBS, []);

        return is_array($stored) ? $stored : [];
    }
}
