<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Crypto;

/**
 * KeySource of a WordPress site: the `QUELORA_COMMENTS_ENCRYPTION_KEY` constant from `wp-config.php`, otherwise the
 * `auth` salt (decision D11).
 */
final class WordPressKeySource implements KeySource
{
    /**
     * Name of the optional constant an administrator defines in `wp-config.php`.
     */
    public const CONSTANT = 'QUELORA_COMMENTS_ENCRYPTION_KEY';

    private ?EncryptionKey $key = null;

    /**
     * {@inheritDoc}
     */
    public function key(): EncryptionKey
    {
        if (null === $this->key) {
            $constant = defined(self::CONSTANT) ? constant(self::CONSTANT) : null;
            // wp_salt() is only called when the constant is absent: it may generate and store a salt on sites whose
            // wp-config.php lacks one, which must not happen when the salt is not needed.
            $this->key = null === $constant
                ? EncryptionKey::fromAuthSalt(wp_salt('auth'))
                : EncryptionKey::resolve($constant, '');
        }

        return $this->key;
    }
}
