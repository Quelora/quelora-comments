<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database;

use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;
use Throwable;

/**
 * Applies pending migrations and records the schema version.
 *
 * Runs on activation and on `plugins_loaded` whenever the stored version is missing or lower than the newest
 * migration (docs/conventions.md, Database). Only one process migrates at a time; the others skip and try again on
 * a later request. The stored version advances after each successful migration, so a failure leaves the database at
 * the last version that was applied completely.
 */
final class MigrationRunner
{
    /**
     * Migrations indexed and sorted by version.
     *
     * @var array<int, Migration>
     */
    private array $migrations = [];

    /**
     * @param OptionStore     $options       Where the schema version is stored.
     * @param Lock            $lock          Prevents concurrent runs.
     * @param list<Migration> $migrations    Every migration the plugin ships, in any order.
     * @param string          $versionOption The option holding the schema version: the plugin's own, or an
     *                                       extension's (ExtensionRegistry), whose migrations are counted apart.
     */
    public function __construct(
        private OptionStore $options,
        private Lock $lock,
        array $migrations,
        private string $versionOption = OptionNames::SCHEMA_VERSION
    ) {
        foreach ($migrations as $migration) {
            $version = $migration->version();
            if ($version < 1) {
                throw new InvalidArgumentException(sprintf('Migration versions start at 1, got %d.', (int) $version));
            }
            if (isset($this->migrations[$version])) {
                throw new InvalidArgumentException(sprintf('Duplicate migration version %d.', (int) $version));
            }
            $this->migrations[$version] = $migration;
        }
        ksort($this->migrations);
    }

    /**
     * Version of the newest migration shipped with the plugin; 0 when there is none.
     */
    public function targetVersion(): int
    {
        return [] === $this->migrations ? 0 : (int) array_key_last($this->migrations);
    }

    /**
     * Version recorded in the database, or null before the first run.
     */
    public function storedVersion(): ?int
    {
        $stored = $this->options->get($this->versionOption);

        return is_numeric($stored) ? (int) $stored : null;
    }

    /**
     * Whether the schema version is missing or behind the newest migration.
     */
    public function needsMigration(): bool
    {
        $stored = $this->storedVersion();

        return null === $stored || $stored < $this->targetVersion();
    }

    /**
     * Applies every pending migration in order and records each version as it completes.
     *
     * @return int|null The schema version after the run, or null when another process holds (or took over) the lock.
     * @throws MigrationFailed When a migration throws; earlier migrations of the run stay recorded.
     * @throws DatabaseError When the lock cannot be read or written.
     */
    public function migrate(): ?int
    {
        if (!$this->lock->acquire()) {
            return null;
        }

        try {
            // Read again under the lock, from the database: another process may have migrated since this request
            // loaded its options, and running a migration twice, or recording an older version, must not happen.
            $this->options->forget($this->versionOption);
            $version = $this->storedVersion() ?? 0;
            foreach ($this->migrations as $target => $migration) {
                if ($target <= $version) {
                    continue;
                }
                // Each migration gets a full lock period; stop if a slow one let the lock expire and be taken over.
                if (!$this->lock->renew()) {
                    return null;
                }
                try {
                    $migration->up();
                } catch (Throwable $error) {
                    throw new MigrationFailed($target, $error);
                }
                $version = $target;
                $this->options->set($this->versionOption, $version, true);
            }
            if (null === $this->storedVersion()) {
                // First run with nothing to apply: record the version so the next requests skip the check.
                $this->options->set($this->versionOption, $version, true);
            }

            return $version;
        } finally {
            $this->lock->release();
        }
    }
}
