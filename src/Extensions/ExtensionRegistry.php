<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions;

use Closure;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Lock;
use Quelora\Comments\Infrastructure\Database\MigrationFailed;
use Quelora\Comments\Infrastructure\Database\MigrationRunner;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are logged, never output.

/**
 * The plugin's extensions and their switches (specs/gamification.md §11.1 item 1, §11.2, §11.3).
 *
 * Known extensions are the plugin's own and those another plugin adds with the `quelora_comments_extensions`
 * filter (an Extension object, or a list of them). Which are on is the `quelora_comments_extensions` option, read
 * only when some extension is known; while none is, the registry reads nothing and registers nothing.
 *
 * - enable(): runs the extension's own migrations (its schema version is counted apart, under a lock of its own),
 *   then its defaults (Extension::install()), then stores the switch.
 * - boot() (`plugins_loaded`): each extension that is on registers its points for the request (ExtensionHooks);
 *   when a new version brought migrations, they run first, and a failure leaves the extension out of the request
 *   and retries after a delay, as the plugin's own migrations do.
 * - disable(): stores the switch; the data stays. The extension's WP-Cron events go at the next `init`
 *   (JobScheduler::schedule()).
 * - uninstall(): with the data-deletion option, every known extension removes its data and the registry its options.
 */
final class ExtensionRegistry
{
    /** The filter through which another plugin adds extensions. */
    public const FILTER = 'quelora_comments_extensions';

    /** Seconds before a request retries an extension's failed migration. */
    private const RETRY_DELAY = 300;

    /** Seconds after which a migration lock left by a crashed request is taken over. */
    public const LOCK_TTL = 600;

    /** @var array<string, Extension>|null Known extensions by id, once discovered. */
    private ?array $known = null;

    /** @var Closure(string): Lock */
    private Closure $locks;

    /** @var Closure(string): void */
    private Closure $report;

    /** @var Closure(): int */
    private Closure $clock;

    /** @var (Closure(list<Extension>): mixed)|null */
    private ?Closure $discover;

    /**
     * @param OptionStore                            $options  The site's options.
     * @param ExtensionPoints                        $points   Receives the registrations of boot().
     * @param Closure(string): Lock                  $locks    The lock of a given option name (OptionLock).
     * @param Closure(string): void                  $report   Receives a line about a failure (the server's log).
     * @param Closure(): int                         $clock    The current Unix time.
     * @param list<Extension>                        $builtIn  The plugin's own extensions.
     * @param (Closure(list<Extension>): mixed)|null $discover Passes the list through the FILTER (apply_filters);
     *                                                         null for the plugin's own only.
     */
    public function __construct(
        private OptionStore $options,
        private ExtensionPoints $points,
        Closure $locks,
        Closure $report,
        Closure $clock,
        private array $builtIn = [],
        ?Closure $discover = null
    ) {
        $this->locks = $locks;
        $this->report = $report;
        $this->clock = $clock;
        $this->discover = $discover;
    }

    /**
     * The known extensions by id. An extension with a malformed id, or the id of one listed before, is left out
     * and reported.
     *
     * @return array<string, Extension>
     */
    public function known(): array
    {
        if (null !== $this->known) {
            return $this->known;
        }
        $candidates = $this->builtIn;
        if (null !== $this->discover) {
            $found = ($this->discover)($this->builtIn);
            $candidates = is_array($found) ? $found : [$found];
        }
        $known = [];
        foreach ($candidates as $extension) {
            if (!$extension instanceof Extension) {
                continue;
            }
            $id = $extension->id();
            if (1 !== preg_match('/^[a-z][a-z0-9-]{0,31}$/D', $id) || isset($known[$id])) {
                ($this->report)(sprintf('Quelora Comments: extension "%s" ignored: invalid or repeated id', $id));
                continue;
            }
            $known[$id] = $extension;
        }
        $this->known = $known;

        return $known;
    }

    /**
     * Whether a known extension is on.
     */
    public function isEnabled(string $id): bool
    {
        if (!isset($this->known()[$id])) {
            return false;
        }

        return true === ($this->switches()[$id]['enabled'] ?? null);
    }

    /**
     * The switch of a known extension, for its settings routes.
     */
    public function switchOf(string $id): ExtensionSwitch
    {
        return new ExtensionSwitch($this, $id);
    }

    /**
     * Turns an extension on: migrations, defaults, switch. Turning on one that is on runs pending migrations and its
     * defaults again (both are safe to repeat).
     *
     * @throws ExtensionFailure When the extension is unknown, or a migration fails or runs in another request.
     */
    public function enable(string $id): void
    {
        $extension = $this->known()[$id] ?? null;
        if (null === $extension) {
            throw new ExtensionFailure(sprintf('Unknown extension "%s".', $id));
        }
        try {
            if (null === $this->migrations($extension)->migrate()) {
                throw new ExtensionFailure(sprintf('The migrations of extension "%s" are running already.', $id));
            }
        } catch (MigrationFailed | DatabaseError $failure) {
            throw new ExtensionFailure(
                sprintf('Extension "%1$s" could not be turned on: %2$s', $id, $failure->getMessage()),
                0,
                $failure
            );
        }
        $this->options->delete(OptionNames::extensionRetryAfter($id));
        $extension->install();
        $this->store($id, true);
    }

    /**
     * Brings an extension's tables to its current schema without turning it on or writing its defaults: an import
     * from Quelora Cloud stores the data of an extension the site may never have turned on (PackageImporter).
     *
     * @throws ExtensionFailure When the extension is unknown, or a migration fails or runs in another request.
     */
    public function prepare(string $id): void
    {
        $extension = $this->known()[$id] ?? null;
        if (null === $extension) {
            throw new ExtensionFailure(sprintf('Unknown extension "%s".', $id));
        }
        try {
            if (null === $this->migrations($extension)->migrate()) {
                throw new ExtensionFailure(sprintf('The migrations of extension "%s" are running already.', $id));
            }
        } catch (MigrationFailed | DatabaseError $failure) {
            throw new ExtensionFailure(
                sprintf('Extension "%1$s" could not prepare its tables: %2$s', $id, $failure->getMessage()),
                0,
                $failure
            );
        }
    }

    /**
     * Turns an extension off, keeping its data. Unknown ids are ignored.
     */
    public function disable(string $id): void
    {
        if (isset($this->known()[$id]) && $this->isEnabled($id)) {
            $this->store($id, false);
        }
    }

    /**
     * Writes the switches option, empty and autoloaded, when some extension is known and the option does not exist
     * yet (activation, and the first request after an update that brought an extension): a missing option would
     * otherwise cost every request one query to find it missing, on a site that never turns an extension on
     * (specs/gamification.md §11.5). Reads nothing while no extension is known or once the option exists.
     */
    public function ensureSwitches(): void
    {
        if ([] === $this->known() || $this->options->has(OptionNames::EXTENSIONS)) {
            return;
        }
        $this->options->set(OptionNames::EXTENSIONS, [], true);
    }

    /**
     * `plugins_loaded`: the extensions that are on register their points for this request.
     */
    public function boot(): void
    {
        foreach ($this->known() as $id => $extension) {
            if (!$this->isEnabled($id) || !$this->schemaReady($extension)) {
                continue;
            }
            $hooks = new ExtensionHooks($this->points, $id);
            $this->points->guard($id, 'register', static function () use ($extension, $hooks): void {
                $extension->register($hooks);
            }, null);
        }
    }

    /**
     * The settings controllers of every known extension, on or off.
     *
     * @return list<AdminController>
     */
    public function settingsControllers(): array
    {
        $controllers = [];
        foreach ($this->known() as $id => $extension) {
            $switch = $this->switchOf($id);
            $own = $this->points->guard(
                $id,
                'settings routes',
                static fn (): array => $extension->settingsControllers($switch),
                []
            );
            array_push($controllers, ...$own);
        }

        return $controllers;
    }

    /**
     * Removes the data of every known extension and the registry's options of every extension the site ever turned
     * on (Uninstaller, with the data-deletion option). An extension whose removal fails is reported; the others go
     * on.
     */
    public function uninstall(): void
    {
        $ids = array_keys($this->switches());
        foreach ($this->known() as $id => $extension) {
            $ids[] = $id;
            $this->points->guard($id, 'uninstall', static function () use ($extension): void {
                $extension->uninstall();
            }, null);
        }
        foreach (array_unique($ids) as $id) {
            $id = (string) $id;
            $this->options->delete(OptionNames::extensionSchema($id));
            $this->options->delete(OptionNames::extensionRetryAfter($id));
            $this->options->delete(OptionNames::extensionLock($id));
        }
        $this->options->delete(OptionNames::EXTENSIONS);
    }

    /**
     * Whether an enabled extension's schema is current, migrating it first when a new version brought migrations.
     * Reads only its autoloaded schema version when nothing is pending.
     */
    private function schemaReady(Extension $extension): bool
    {
        $id = $extension->id();
        $migrations = $this->migrations($extension);
        if (!$migrations->needsMigration()) {
            return true;
        }
        $retryAfter = $this->options->get(OptionNames::extensionRetryAfter($id));
        if (is_numeric($retryAfter) && (int) $retryAfter > ($this->clock)()) {
            return false;
        }
        try {
            if (null === $migrations->migrate()) {
                return false;
            }
        } catch (MigrationFailed | DatabaseError $failure) {
            ($this->report)(sprintf('Quelora Comments: extension %1$s: %2$s', $id, $failure->getMessage()));
            $this->options->set(OptionNames::extensionRetryAfter($id), ($this->clock)() + self::RETRY_DELAY, false);

            return false;
        }
        $this->options->delete(OptionNames::extensionRetryAfter($id));

        return true;
    }

    /**
     * The migration runner of an extension: its migrations, its schema version, its lock.
     */
    private function migrations(Extension $extension): MigrationRunner
    {
        $id = $extension->id();

        return new MigrationRunner(
            $this->options,
            ($this->locks)(OptionNames::extensionLock($id)),
            $extension->migrations(),
            OptionNames::extensionSchema($id)
        );
    }

    /**
     * The stored switches.
     *
     * @return array<string, array<string, mixed>>
     */
    private function switches(): array
    {
        $stored = $this->options->get(OptionNames::EXTENSIONS, []);
        $switches = [];
        foreach (is_array($stored) ? $stored : [] as $id => $switch) {
            if (is_string($id) && is_array($switch)) {
                $switches[$id] = $switch;
            }
        }

        return $switches;
    }

    /**
     * Stores one extension's switch, autoloaded: every request reads it.
     */
    private function store(string $id, bool $enabled): void
    {
        $switches = $this->switches();
        $switches[$id] = ['enabled' => $enabled];
        $this->options->set(OptionNames::EXTENSIONS, $switches, true);
    }
}
