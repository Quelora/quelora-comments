<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * Keeps the current import from Quelora Cloud in the option `quelora_comments_import`, not autoloaded: only the
 * import's routes and jobs, and the migration's switch back to local mode, read it; never a page view.
 */
final class ImportRunStore
{
    public function __construct(private OptionStore $options)
    {
    }

    /**
     * The current import, or null.
     */
    public function load(): ?ImportRun
    {
        $this->options->forget(OptionNames::IMPORT);

        return ImportRun::fromArray($this->options->get(OptionNames::IMPORT));
    }

    /**
     * Saves the current import.
     */
    public function save(ImportRun $run): void
    {
        $this->options->set(OptionNames::IMPORT, $run->toArray(), false);
    }

    /**
     * Forgets the current import.
     */
    public function clear(): void
    {
        $this->options->delete(OptionNames::IMPORT);
    }

    /**
     * When the package of the last finished import was made (`manifest.created_at`, epoch milliseconds), and whether
     * an import is under way: what the switch back to local mode needs (CloudMigration).
     *
     * @return array{working: bool, importedPackageAt: int|null}
     */
    public function summary(): array
    {
        $run = $this->load();
        if (null === $run) {
            return ['working' => false, 'importedPackageAt' => null];
        }

        return [
            'working' => ImportRun::IMPORTING === $run->status && null === $run->importedAt,
            'importedPackageAt' => null !== $run->importedAt ? $run->manifest?->createdAt : null,
        ];
    }
}
