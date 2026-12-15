<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database;

/**
 * A non-blocking mutex shared by every PHP process of the site.
 */
interface Lock
{
    /**
     * Takes the lock if it is free (or held past its expiry). Never waits.
     *
     * @return bool True when this process now holds the lock.
     * @throws DatabaseError When the lock storage cannot be read or written.
     */
    public function acquire(): bool;

    /**
     * Extends the expiry of the lock this process holds, before more long-running work.
     *
     * @return bool False when this process no longer holds the lock (it expired and another process took it over).
     * @throws DatabaseError When the lock storage cannot be written.
     */
    public function renew(): bool;

    /**
     * Releases the lock if this process holds it; a lock taken over by another process is left alone.
     */
    public function release(): void;
}
