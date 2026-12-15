<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Packs;

use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * Keeps the current pack import in the option `quelora_gamification_pack_import`, not autoloaded: only the import's
 * routes, its job and WP-CLI read it, never a page view. Removed on uninstall with the extension's options.
 */
final class PackRunStore
{
    public const OPTION = 'quelora_gamification_pack_import';

    public function __construct(private OptionStore $options)
    {
    }

    /**
     * The current import, read from the database (a job or another request may have changed it), or null.
     */
    public function load(): ?PackRun
    {
        $this->options->forget(self::OPTION);

        return PackRun::fromArray($this->options->get(self::OPTION));
    }

    /**
     * Saves the current import.
     */
    public function save(PackRun $run): void
    {
        $this->options->set(self::OPTION, $run->toArray(), false);
    }

    /**
     * Forgets the current import.
     */
    public function clear(): void
    {
        $this->options->delete(self::OPTION);
    }
}
