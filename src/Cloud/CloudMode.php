<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud;

use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * The site's mode (specs/cloud-mode.md §1.1): `local` (the default), `migrating` or `cloud`. Read from
 * `quelora_comments_mode`; a missing or unknown value is `local`, so a damaged option never sends traffic to the cloud.
 * The mode switch (stage 5.7) is the only writer.
 */
final class CloudMode
{
    public const LOCAL = 'local';

    public const MIGRATING = 'migrating';

    public const CLOUD = 'cloud';

    public function __construct(private OptionStore $options)
    {
    }

    /**
     * The mode in force.
     */
    public function current(): string
    {
        $value = $this->options->get(OptionNames::MODE);

        return in_array($value, [self::MIGRATING, self::CLOUD], true) ? $value : self::LOCAL;
    }

    /**
     * Whether the site runs in local mode.
     */
    public function isLocal(): bool
    {
        return self::LOCAL === $this->current();
    }
}
