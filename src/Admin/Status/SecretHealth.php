<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Status;

/**
 * Whether the stored secrets can still be read with the key in force (decision D11): a changed salt or constant
 * leaves ciphers nobody can decrypt, which only means entering them again.
 *
 * @immutable
 */
final class SecretHealth
{
    /** The key in force is usable, so the stored secrets were tried: `unreadable` counts those that failed. */
    public const CHECKED = 'checked';

    /** `QUELORA_COMMENTS_ENCRYPTION_KEY` is defined but is not 64 hexadecimal characters. */
    public const INVALID_KEY = 'invalid-key';

    /** The OpenSSL extension is missing: nothing can be encrypted or decrypted. */
    public const NO_CRYPTO = 'no-crypto';

    /**
     * @param string $state      One of the constants.
     * @param int    $unreadable Stored secrets that no longer decrypt (0 unless CHECKED).
     */
    public function __construct(public string $state, public int $unreadable = 0)
    {
    }
}
