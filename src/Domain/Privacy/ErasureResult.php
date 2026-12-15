<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Privacy;

/**
 * What one page of a member's erasure did.
 */
final class ErasureResult
{
    /**
     * @param bool $removed    Whether this page removed or rewrote anything.
     * @param bool $linkKept   Whether the anonymized profile stays linked to the account (a banned member).
     * @param bool $done       Whether the erasure is complete.
     * @param bool $anonymized Whether this page anonymized the profile (once per member: a repeated erasure finds
     *                         it anonymous already).
     */
    public function __construct(
        public bool $removed,
        public bool $linkKept,
        public bool $done,
        public bool $anonymized = false
    ) {
    }
}
