<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * Keeps the current export in the option `quelora_comments_export`, not autoloaded: only the export's routes and jobs
 * read it, never a page view.
 */
final class ExportRunStore
{
    public function __construct(private OptionStore $options)
    {
    }

    /**
     * The current export, or null.
     */
    public function load(): ?ExportRun
    {
        $this->options->forget(OptionNames::EXPORT);

        return ExportRun::fromArray($this->options->get(OptionNames::EXPORT));
    }

    /**
     * Saves the current export.
     */
    public function save(ExportRun $run): void
    {
        $this->options->set(OptionNames::EXPORT, $run->toArray(), false);
    }

    /**
     * Forgets the current export.
     */
    public function clear(): void
    {
        $this->options->delete(OptionNames::EXPORT);
    }
}
