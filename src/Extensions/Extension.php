<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions;

use Quelora\Comments\Infrastructure\Database\Migration;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;

/**
 * An optional part of the plugin, off until an administrator turns it on (specs/gamification.md §11.1, §11.2): it
 * talks to the core only through these methods and ExtensionHooks, so it could ship as a plugin of its own. The
 * plugin lists its own extensions; another plugin adds one with the `quelora_comments_extensions` filter
 * (ExtensionRegistry::FILTER).
 *
 * While off it costs nothing: no table (its migrations run on the first enable), no option of its own, no route
 * other than its settingsControllers(), no listener, no job, nothing in the widget's configuration. Turning it off
 * keeps its data; an uninstall with the data-deletion option removes it.
 */
interface Extension
{
    /**
     * The extension's id, stable across versions: 1 to 32 lowercase letters, digits and `-`, starting with a letter.
     * It names the extension's options and its log lines.
     */
    public function id(): string;

    /**
     * The extension's own migrations, numbered from 1 and counted apart from the plugin's. They run when the
     * extension is turned on and, while it is on, when a new version brings more.
     *
     * @return list<Migration>
     */
    public function migrations(): array;

    /**
     * Writes the extension's defaults after its migrations, each time it is turned on: only where nothing is
     * stored yet, so turning it on again never overwrites what the administrator set.
     */
    public function install(): void;

    /**
     * The admin controllers that exist whether the extension is on or off: the routes that turn it on and off and
     * answer its settings. Usually none or one.
     *
     * @param ExtensionSwitch $switch Turns this extension on and off.
     * @return list<AdminController>
     */
    public function settingsControllers(ExtensionSwitch $switch): array;

    /**
     * Registers what the extension does while it is on: called once per request, early (`plugins_loaded`), only
     * while it is on. It must only register: the work happens when the core calls what was registered.
     */
    public function register(ExtensionHooks $hooks): void;

    /**
     * Removes the extension's tables, options and files: an uninstall of the plugin with the data-deletion option,
     * whether the extension is on or off. Must not fail when nothing was ever created.
     */
    public function uninstall(): void;
}
