<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

use RuntimeException;

/**
 * An export that cannot start now, with its reason: the site is in cloud mode (`not_local`), another export runs
 * (`export_running`), or the site is moving to Quelora Cloud and the export must be the migration's (`migrating`:
 * the migration takes the fingerprint of the data its export starts from, specs/cloud-mode.md §6.5).
 */
final class ExportRefused extends RuntimeException
{
    public const NOT_LOCAL = 'not_local';

    public const RUNNING = 'export_running';

    public const MIGRATING = 'migrating';

    /**
     * @param string $reason NOT_LOCAL, RUNNING or MIGRATING.
     */
    private function __construct(public string $reason)
    {
        parent::__construct($reason);
    }

    /**
     * A refusal for a reason.
     */
    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
