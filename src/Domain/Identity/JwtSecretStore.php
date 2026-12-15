<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

use Closure;
use Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable;
use Quelora\Comments\Infrastructure\Crypto\InvalidEncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * The local signing secret of user tokens (specs/widget-integration.md §7.2): 64 random bytes, generated on
 * activation (and on first use when missing), stored encrypted like every other secret, never transmitted.
 *
 * The secret is kept as base64url text because the cipher stores UTF-8 plaintexts; the HMAC key is that text, as in
 * the original plugin, whose secret was a string. A cipher that no longer decrypts (the WordPress salts were rotated
 * without `QUELORA_COMMENTS_ENCRYPTION_KEY`) is replaced by a new secret: the only cost is that tokens issued before
 * stop validating, and the front end mints new ones (they live 15 minutes anyway).
 */
final class JwtSecretStore
{
    /**
     * Random bytes behind the secret: a 512-bit key, the block size of SHA-256, which HMAC uses in full.
     */
    private const SECRET_BYTES = 64;

    /** @var Closure(int): string */
    private Closure $randomBytes;

    private ?Secret $secret = null;

    /**
     * @param OptionStore             $options     The site's options.
     * @param SecretCipher            $cipher      Encrypts the secret at rest.
     * @param Closure(int): string|null $randomBytes Cryptographic random source; random_bytes() when null.
     */
    public function __construct(
        private OptionStore $options,
        private SecretCipher $cipher,
        ?Closure $randomBytes = null
    ) {
        $this->randomBytes = $randomBytes ?? static fn (int $length): string => random_bytes($length);
    }

    /**
     * Creates the secret unless a readable one is stored (activation). Reads the option even when this object already
     * holds a secret: the plugin may be reactivated after the option was removed.
     *
     * @throws CryptoUnavailable    When OpenSSL is missing; the secret is then created on first use, if ever.
     * @throws InvalidEncryptionKey When the configured encryption key is malformed.
     */
    public function ensure(): void
    {
        $this->secret = null;
        $this->secret();
    }

    /**
     * The signing secret, created when missing or unreadable.
     *
     * @throws CryptoUnavailable    When OpenSSL is missing.
     * @throws InvalidEncryptionKey When the configured encryption key is malformed.
     */
    public function secret(): Secret
    {
        if (null !== $this->secret) {
            return $this->secret;
        }
        $stored = $this->options->get(OptionNames::JWT_SECRET);
        if (is_string($stored) && '' !== $stored) {
            try {
                return $this->secret = $this->cipher->decrypt($stored);
            } catch (UndecryptableSecret) {
                // Replaced below: a secret nobody can read signs and verifies nothing.
            }
        }

        return $this->rotate();
    }

    /**
     * Replaces the secret with a new one; every token issued before stops validating.
     *
     * @throws CryptoUnavailable    When OpenSSL is missing.
     * @throws InvalidEncryptionKey When the configured encryption key is malformed.
     */
    public function rotate(): Secret
    {
        $plaintext = Base64Url::encode(($this->randomBytes)(self::SECRET_BYTES));
        // Not autoloaded: only token requests read it, never a plain page view.
        $this->options->set(OptionNames::JWT_SECRET, $this->cipher->encrypt($plaintext), false);

        // Two requests that both found no secret race here; reading back the stored value makes the loser adopt the
        // winner's secret instead of signing with one that is no longer stored.
        $this->options->forget(OptionNames::JWT_SECRET);
        $stored = $this->options->get(OptionNames::JWT_SECRET);
        if (is_string($stored) && '' !== $stored) {
            try {
                return $this->secret = $this->cipher->decrypt($stored);
            } catch (UndecryptableSecret) {
                // Cannot happen with the cipher that just wrote it; fall back to the value generated here.
            }
        }

        return $this->secret = Secret::of($plaintext);
    }
}
