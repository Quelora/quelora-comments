<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud;

use Quelora\Comments\Cloud\Connection\CloudConnectionStore;
use Quelora\Comments\Domain\Identity\TokenKey;
use Quelora\Comments\Domain\Identity\TokenKeyUnavailable;
use Quelora\Comments\Infrastructure\Crypto\Secret;

/**
 * The key of user tokens in cloud mode (specs/cloud-mode.md §5.2, decision D97): the cloud widget secret
 * (`quelora_sso_secret_key`, the client's `login.jwtSecret`), with which the cloud public API verifies them, and that
 * API's URL as `iss` and `aud` (the cloud checks only the signature and `exp`).
 */
final class CloudTokenKey implements TokenKey
{
    /**
     * @param CloudConnectionStore $store The saved connection.
     */
    public function __construct(private CloudConnectionStore $store)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function secret(): Secret
    {
        $secret = $this->store->widgetSecret();
        if (!$secret->hasValue()) {
            throw new TokenKeyUnavailable('No readable cloud widget secret.');
        }

        return $secret;
    }

    /**
     * {@inheritDoc}
     */
    public function issuer(): string
    {
        return $this->store->publicApiUrl();
    }
}
