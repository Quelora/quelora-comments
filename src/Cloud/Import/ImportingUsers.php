<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use Closure;

/**
 * Says that the import is creating WordPress accounts for imported profiles (ProfileLinker), so the cloud sync's
 * `user_register` hook (CloudSyncHooks, registered in cloud mode) does not send them to Quelora Cloud as new members:
 * their profiles come from the cloud already, under their own `author`.
 */
final class ImportingUsers
{
    private int $depth = 0;

    /**
     * Runs the work with the flag set.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public function run(Closure $work): mixed
    {
        ++$this->depth;
        try {
            return $work();
        } finally {
            --$this->depth;
        }
    }

    /**
     * Whether an import is creating accounts now.
     */
    public function active(): bool
    {
        return $this->depth > 0;
    }
}
