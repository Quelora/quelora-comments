<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

use Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable;
use Quelora\Comments\Infrastructure\Crypto\InvalidEncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\Secret;

/**
 * What a user token is signed with, and for whom (specs/widget-integration.md §7.2): the secret and the API the token
 * is for (`iss` and `aud`). Local mode signs with the site's own secret for its REST API (LocalTokenKey); cloud mode
 * with the cloud widget secret for the cloud public API (specs/cloud-mode.md §5.2).
 */
interface TokenKey
{
    /**
     * The signing secret.
     *
     * @throws CryptoUnavailable    When the secret cannot be stored or read (no OpenSSL).
     * @throws InvalidEncryptionKey When the configured encryption key is malformed.
     * @throws TokenKeyUnavailable  When no usable secret is stored (cloud mode without a readable widget secret).
     */
    public function secret(): Secret;

    /**
     * The API base URL the token is for, its `iss` and `aud`.
     */
    public function issuer(): string;
}
