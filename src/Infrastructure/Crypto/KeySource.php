<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Crypto;

/**
 * Supplies the key that encrypts stored secrets.
 *
 * Resolved lazily, so that requests which never touch a secret (every public page) never read the salts.
 */
interface KeySource
{
    /**
     * The key in force for this site.
     *
     * @throws InvalidEncryptionKey When the configured key is malformed.
     */
    public function key(): EncryptionKey;
}
