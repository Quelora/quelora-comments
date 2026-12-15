<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud;

use Quelora\Comments\Domain\Identity\TokenKey;
use Quelora\Comments\Infrastructure\Crypto\Secret;

/**
 * The token key of the site's mode, read per token: the cloud's in cloud mode, the site's own in local and migrating
 * mode (the widget talks to the site's API until the switch). The cloud secrets are never used in local mode, and the
 * local secret never in cloud mode (specs/cloud-mode.md §4.1).
 */
final class ModeTokenKey implements TokenKey
{
    /**
     * @param CloudMode $mode  The site's mode.
     * @param TokenKey  $local The key of local mode.
     * @param TokenKey  $cloud The key of cloud mode.
     */
    public function __construct(private CloudMode $mode, private TokenKey $local, private TokenKey $cloud)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function secret(): Secret
    {
        return $this->key()->secret();
    }

    /**
     * {@inheritDoc}
     */
    public function issuer(): string
    {
        return $this->key()->issuer();
    }

    /**
     * The key in force.
     */
    private function key(): TokenKey
    {
        return CloudMode::CLOUD === $this->mode->current() ? $this->cloud : $this->local;
    }
}
