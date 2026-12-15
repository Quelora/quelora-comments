<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\WebPush;

use Closure;
use Quelora\Comments\Domain\Identity\Base64Url;
use Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable;
use Quelora\Comments\Infrastructure\Crypto\InvalidEncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * The site's Web Push switch and VAPID keys (decision D141).
 *
 * - `quelora_comments_push` (autoloaded, JSON): `{"enabled": bool, "publicKey": "<base64url>", "createdAt": <unix>}`.
 *   Pages and `/config` read it on every view, so it holds nothing secret.
 * - `quelora_comments_push_private_key` (not autoloaded): the private scalar, base64url, encrypted with the plugin's
 *   cipher like the providers' keys (SecretCipher); only sending decrypts it. It is never returned to a browser.
 *
 * The plugin makes the keys itself (P-256) the first time push is turned on, and makes new ones on request
 * (rotate()); the caller then drops every subscription, which only the old keys can reach. A private key that no
 * longer decrypts (the WordPress salts changed without `QUELORA_COMMENTS_ENCRYPTION_KEY`) stops sending until the
 * administrator imports the site's key file again or rotates the keys.
 *
 * The administrator can also carry the pair to another server, a reinstall or another site (decision D153):
 * exportable() gives it for the key file (PushKeyFile), import() stores a pair read from one. Importing keeps the
 * switch; when the public key changes, the caller drops every subscription, as after rotate().
 */
final class PushKeys
{
    /** import(): the site already had this pair. */
    public const IMPORT_UNCHANGED = 'unchanged';

    /** import(): the site's public key, whose private half could no longer be read, is usable again. */
    public const IMPORT_RESTORED = 'restored';

    /** import(): another pair replaced the site's keys (or the site had none). */
    public const IMPORT_REPLACED = 'replaced';

    /** @var Closure(): array{string, string} */
    private Closure $generate;

    /** @var Closure(): int */
    private Closure $now;

    /**
     * @param OptionStore                            $options  The site's options.
     * @param SecretCipher                           $cipher   Encrypts the private key at rest.
     * @param (Closure(): array{string, string})|null $generate A new [private, public] key pair; P256::generate().
     * @param (Closure(): int)|null                  $now      Unix time; time().
     */
    public function __construct(
        private OptionStore $options,
        private SecretCipher $cipher,
        ?Closure $generate = null,
        ?Closure $now = null
    ) {
        $this->generate = $generate ?? static fn (): array => P256::generate();
        $this->now = $now ?? static fn (): int => time();
    }

    /**
     * The stored switch and public key.
     *
     * @return array{enabled: bool, publicKey: string|null, createdAt: int|null}
     */
    public function state(): array
    {
        $stored = $this->options->get(OptionNames::PUSH);
        $value = is_string($stored) ? json_decode($stored, true) : null;
        $value = is_array($value) ? $value : [];
        $key = $value['publicKey'] ?? null;
        $key = is_string($key) && null !== Base64Url::decode($key) ? $key : null;
        $created = $value['createdAt'] ?? null;

        return [
            'enabled' => true === ($value['enabled'] ?? null) && null !== $key,
            'publicKey' => $key,
            'createdAt' => is_int($created) ? $created : null,
        ];
    }

    /**
     * Whether push is on (and has keys).
     */
    public function enabled(): bool
    {
        return $this->state()['enabled'];
    }

    /**
     * The public key the widget subscribes with (`/config` `vapid.publicKey`), while push is on.
     */
    public function publicKey(): ?string
    {
        $state = $this->state();

        return $state['enabled'] ? $state['publicKey'] : null;
    }

    /**
     * Turns push on or off; turning it on the first time makes the keys.
     *
     * @throws CryptoUnavailable    When OpenSSL cannot make or encrypt a key.
     * @throws InvalidEncryptionKey When the configured encryption key is malformed.
     */
    public function setEnabled(bool $enabled): void
    {
        $state = $this->state();
        if ($enabled && (null === $state['publicKey'] || !$this->options->has(OptionNames::PUSH_PRIVATE_KEY))) {
            $this->rotate(true);
            return;
        }
        $this->write($enabled, $state['publicKey'], $state['createdAt']);
    }

    /**
     * Replaces the keys with new ones and keeps the switch as it is (or sets it); returns the new public key. Every
     * subscription made with the old public key stops working: the caller removes them.
     *
     * @param bool|null $enabled The switch to store with the keys; null keeps the current one.
     * @throws CryptoUnavailable    When OpenSSL cannot make or encrypt a key.
     * @throws InvalidEncryptionKey When the configured encryption key is malformed.
     */
    public function rotate(?bool $enabled = null): string
    {
        [$private, $public] = ($this->generate)();
        $publicKey = Base64Url::encode($public);
        $this->options->set(
            OptionNames::PUSH_PRIVATE_KEY,
            $this->cipher->encrypt(Base64Url::encode($private)),
            false
        );
        $this->write($enabled ?? $this->state()['enabled'], $publicKey, ($this->now)());

        return $publicKey;
    }

    /**
     * The pair to write in a key file: [private scalar, public key, createdAt], raw. Null when there are no keys or
     * the private key no longer decrypts.
     *
     * @return array{string, string, int}|null
     * @throws InvalidEncryptionKey When the configured encryption key is malformed.
     * @throws CryptoUnavailable    When OpenSSL is missing.
     */
    public function exportable(): ?array
    {
        $pair = $this->signingKeys();
        if (null === $pair) {
            return null;
        }

        return [$pair[0], $pair[1], $this->state()['createdAt'] ?? ($this->now)()];
    }

    /**
     * Stores a pair read from a key file (PushKeyFile::read(), which checked that the keys are one pair) and keeps
     * the switch as it is.
     *
     * - IMPORT_UNCHANGED: the site already has this pair, readable; nothing is written.
     * - IMPORT_RESTORED: the site has this public key but its private half no longer decrypts (new salts, same
     *   database) or is missing; the private key is stored again, encrypted with the cipher in force. The
     *   subscriptions were made with this public key and keep working.
     * - IMPORT_REPLACED: another pair, or none before; the caller removes every subscription, which only the old keys
     *   reach.
     *
     * @param string   $privateKey The private scalar, raw.
     * @param string   $publicKey  The uncompressed public key, raw.
     * @param int|null $createdAt  When the pair was made; null for unknown (now, or the date already stored).
     * @return string One of the IMPORT_* outcomes.
     * @throws CryptoUnavailable    When OpenSSL cannot encrypt the key.
     * @throws InvalidEncryptionKey When the configured encryption key is malformed.
     */
    public function import(string $privateKey, string $publicKey, ?int $createdAt): string
    {
        $state = $this->state();
        $current = $this->signingKeys();
        if (null !== $current && hash_equals($current[0], $privateKey) && $current[1] === $publicKey) {
            return self::IMPORT_UNCHANGED;
        }
        $outcome = Base64Url::encode($publicKey) === $state['publicKey']
            ? self::IMPORT_RESTORED
            : self::IMPORT_REPLACED;
        $this->options->set(
            OptionNames::PUSH_PRIVATE_KEY,
            $this->cipher->encrypt(Base64Url::encode($privateKey)),
            false
        );
        $created = $createdAt
            ?? (self::IMPORT_RESTORED === $outcome ? $state['createdAt'] : null)
            ?? ($this->now)();
        $this->write($state['enabled'], Base64Url::encode($publicKey), $created);

        return $outcome;
    }

    /**
     * The signing key pair: [private scalar, public key], raw. Null when there are no keys or the private key no
     * longer decrypts.
     *
     * @return array{string, string}|null
     * @throws InvalidEncryptionKey When the configured encryption key is malformed.
     * @throws CryptoUnavailable    When OpenSSL is missing.
     */
    public function signingKeys(): ?array
    {
        $public = $this->state()['publicKey'];
        $stored = $this->options->get(OptionNames::PUSH_PRIVATE_KEY);
        if (null === $public || !is_string($stored) || '' === $stored) {
            return null;
        }
        try {
            $private = Base64Url::decode($this->cipher->decrypt($stored)->reveal());
        } catch (UndecryptableSecret) {
            return null;
        }
        $publicBytes = Base64Url::decode($public);
        if (null === $private || P256::SCALAR_BYTES !== strlen($private) || null === $publicBytes) {
            return null;
        }

        return [$private, $publicBytes];
    }

    /**
     * Whether keys exist whose private half cannot be read any more (the administrator must rotate them).
     *
     * @throws InvalidEncryptionKey When the configured encryption key is malformed.
     * @throws CryptoUnavailable    When OpenSSL is missing.
     */
    public function unreadable(): bool
    {
        return null !== $this->state()['publicKey'] && null === $this->signingKeys();
    }

    /**
     * Stores the switch and the public key.
     */
    private function write(bool $enabled, ?string $publicKey, ?int $createdAt): void
    {
        $this->options->set(OptionNames::PUSH, (string) json_encode([
            'enabled' => $enabled,
            'publicKey' => $publicKey,
            'createdAt' => $createdAt,
        ]), true);
    }
}
