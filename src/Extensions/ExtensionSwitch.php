<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions;

/**
 * Turns one extension on and off, for its settings routes (Extension::settingsControllers()). The switch is stored
 * by the core (ExtensionRegistry).
 */
final class ExtensionSwitch
{
    /**
     * @param ExtensionRegistry $registry  The registry that stores the switch.
     * @param string            $extension The extension id.
     */
    public function __construct(private ExtensionRegistry $registry, private string $extension)
    {
    }

    /**
     * Whether the extension is on.
     */
    public function isEnabled(): bool
    {
        return $this->registry->isEnabled($this->extension);
    }

    /**
     * Turns the extension on: runs its pending migrations, then its defaults, then stores the switch. Takes effect
     * from the next request.
     *
     * @throws ExtensionFailure When a migration fails or runs in another request; the extension stays off.
     */
    public function enable(): void
    {
        $this->registry->enable($this->extension);
    }

    /**
     * Turns the extension off, keeping its data. Takes effect from the next request.
     */
    public function disable(): void
    {
        $this->registry->disable($this->extension);
    }
}
