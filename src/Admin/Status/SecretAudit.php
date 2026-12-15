<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Status;

use Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable;
use Quelora\Comments\Infrastructure\Crypto\InvalidEncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\KeySource;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;

/**
 * Counts the stored secrets that no longer decrypt: the provider keys of the site settings, the token signing
 * secret and the private VAPID key of Web Push (decision D141; the administrator imports the site's push key file
 * again, D153, or rotates the keys to replace it).
 * Read only: an unreadable signing secret is replaced on the next token request (JwtSecretStore), never here.
 */
final class SecretAudit
{
    /**
     * @param SiteSettingsStore $settings The site settings and their secrets.
     * @param OptionStore       $options  Where the signing secret is stored.
     * @param SecretCipher      $cipher   The cipher of both.
     * @param KeySource         $keys     The key in force, checked even when no secret is stored.
     */
    public function __construct(
        private SiteSettingsStore $settings,
        private OptionStore $options,
        private SecretCipher $cipher,
        private KeySource $keys
    ) {
    }

    /**
     * The state of the stored secrets under the key in force.
     */
    public function check(): SecretHealth
    {
        if (!function_exists('openssl_decrypt')) {
            return new SecretHealth(SecretHealth::NO_CRYPTO);
        }
        try {
            $this->keys->key();
            $unreadable = count($this->settings->load()->unreadableSecrets());
            if (!$this->signingSecretReadable()) {
                ++$unreadable;
            }
            if (!$this->readable(OptionNames::PUSH_PRIVATE_KEY)) {
                ++$unreadable;
            }
        } catch (InvalidEncryptionKey) {
            return new SecretHealth(SecretHealth::INVALID_KEY);
        } catch (CryptoUnavailable) {
            return new SecretHealth(SecretHealth::NO_CRYPTO);
        }

        return new SecretHealth(SecretHealth::CHECKED, $unreadable);
    }

    /**
     * Whether the token signing secret decrypts; a missing one counts as readable (it is created on first use).
     *
     * @throws InvalidEncryptionKey When the configured key is malformed.
     * @throws CryptoUnavailable    When OpenSSL is missing.
     */
    private function signingSecretReadable(): bool
    {
        return $this->readable(OptionNames::JWT_SECRET);
    }

    /**
     * Whether the encrypted option decrypts; a missing one counts as readable.
     *
     * @throws InvalidEncryptionKey When the configured key is malformed.
     * @throws CryptoUnavailable    When OpenSSL is missing.
     */
    private function readable(string $option): bool
    {
        $stored = $this->options->get($option);
        if (!is_string($stored) || '' === $stored) {
            return true;
        }
        try {
            $this->cipher->decrypt($stored);
        } catch (UndecryptableSecret) {
            return false;
        }

        return true;
    }
}
