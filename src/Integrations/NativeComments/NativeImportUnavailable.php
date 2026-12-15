<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\NativeComments;

use RuntimeException;

/**
 * The import of native comments was asked for outside local mode: in cloud mode the comments live in Quelora Cloud,
 * and the local tables are frozen (specs/cloud-mode.md §3.6, §6.3; decision D113). Import in local mode, before moving
 * to the cloud.
 */
final class NativeImportUnavailable extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The import of WordPress comments is available in local mode only.');
    }
}
