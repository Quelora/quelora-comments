<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Connection;

use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * The stored cloud connection (specs/cloud-mode.md §2, §4.1): the dashboard and public API URLs, the site key and
 * the widget secret, both encrypted with SecretCipher (decision D11). Reading never calls the network.
 *
 * The older cloud-only plugin kept the widget secret in plain text under the same option; such a value is encrypted
 * on first read. A cipher that no longer decrypts (the salts were rotated without `QUELORA_COMMENTS_ENCRYPTION_KEY`)
 * reads as no secret, and unreadable() says so, so the Cloud tab can ask for the connection string again.
 */
final class CloudConnectionStore
{
    /** What SecretCipher writes: a 16-byte IV and the ciphertext, in lower-case hexadecimal. */
    private const CIPHER = '/^[0-9a-f]{32}:(?:[0-9a-f]{32})+$/D';

    /**
     * @param OptionStore       $options The site's options.
     * @param SecretCipher      $cipher  Encrypts the secrets at rest.
     * @param CloudDevOverrides $dev     Development URL overrides.
     */
    public function __construct(
        private OptionStore $options,
        private SecretCipher $cipher,
        private CloudDevOverrides $dev
    ) {
    }

    /**
     * Whether a connection is saved: a dashboard API URL, and a site key or a widget secret. Reads options only.
     */
    public function isConnected(): bool
    {
        $url = $this->options->get(OptionNames::CLOUD_DASHBOARD_API_URL);

        return is_string($url) && '' !== $url
            && ($this->options->has(OptionNames::CLOUD_KEY) || $this->options->has(OptionNames::CLOUD_WIDGET_SECRET));
    }

    /**
     * The saved connection, with the development overrides applied; null when none is saved.
     *
     * @param string $cid The site's `cid` (`quelora_client_id`).
     */
    public function load(string $cid): ?CloudConnection
    {
        if (!$this->isConnected()) {
            return null;
        }
        $dashboard = (string) $this->options->get(OptionNames::CLOUD_DASHBOARD_API_URL);

        return new CloudConnection(
            $cid,
            $this->dev->dashboardApiUrl() ?? $dashboard,
            $this->publicApiUrl(),
            $this->siteKey(),
            $this->widgetSecret()
        );
    }

    /**
     * The public API URL of the saved connection, the development override applied; `""` when none is saved. Reads
     * options only and decrypts nothing: page views call it in cloud mode.
     */
    public function publicApiUrl(): string
    {
        if (!$this->isConnected()) {
            return '';
        }
        $public = $this->options->get(OptionNames::CLOUD_API_URL);

        return $this->dev->publicApiUrl() ?? (is_string($public) ? $public : '');
    }

    /**
     * Saves a connection. The `cid` is not stored here (`quelora_client_id` is the site's identity, ClientId).
     *
     * @throws \Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable    When OpenSSL is missing.
     * @throws \Quelora\Comments\Infrastructure\Crypto\InvalidEncryptionKey When the encryption key is malformed.
     */
    public function save(CloudConnection $connection): void
    {
        if (null === $connection->siteKey) {
            $this->options->delete(OptionNames::CLOUD_KEY);
        } else {
            $key = json_encode([
                'keyId' => $connection->siteKey->keyId,
                'secret' => $this->cipher->encrypt($connection->siteKey->secret->reveal()),
            ]);
            $this->options->set(OptionNames::CLOUD_KEY, (string) $key, false);
        }
        if ($connection->widgetSecret->hasValue()) {
            $this->options->set(
                OptionNames::CLOUD_WIDGET_SECRET,
                $this->cipher->encrypt($connection->widgetSecret->reveal()),
                false
            );
        } else {
            $this->options->delete(OptionNames::CLOUD_WIDGET_SECRET);
        }
        $this->options->set(OptionNames::CLOUD_DASHBOARD_API_URL, $connection->dashboardApiUrl, false);
        // Autoloaded: in cloud mode the widget's configuration reads it on page views (stage 5.3).
        $this->options->set(OptionNames::CLOUD_API_URL, $connection->publicApiUrl, true);
    }

    /**
     * Deletes the site key, the widget secret and the cloud URLs (Disconnect).
     */
    public function clear(): void
    {
        $this->options->delete(OptionNames::CLOUD_KEY);
        $this->options->delete(OptionNames::CLOUD_WIDGET_SECRET);
        $this->options->delete(OptionNames::CLOUD_DASHBOARD_API_URL);
        $this->options->delete(OptionNames::CLOUD_API_URL);
    }

    /**
     * The stored site key; null when none is stored or it cannot be read.
     */
    public function siteKey(): ?SiteKey
    {
        $stored = $this->options->get(OptionNames::CLOUD_KEY);
        $stored = is_string($stored) ? json_decode($stored, true) : $stored;
        if (!is_array($stored) || !is_string($stored['keyId'] ?? null) || !is_string($stored['secret'] ?? null)) {
            return null;
        }
        try {
            return new SiteKey($stored['keyId'], $this->cipher->decrypt($stored['secret']));
        } catch (UndecryptableSecret | InvalidArgumentException) {
            return null;
        }
    }

    /**
     * The stored widget secret; the absent secret when none is stored or it cannot be read. A plain-text value left
     * by the older plugin is encrypted here.
     */
    public function widgetSecret(): Secret
    {
        $stored = $this->options->get(OptionNames::CLOUD_WIDGET_SECRET);
        if (!is_string($stored) || '' === trim($stored)) {
            return Secret::none();
        }
        if (1 !== preg_match(self::CIPHER, $stored)) {
            // The older plugin's plain text: encrypted at rest from now on.
            $secret = Secret::of(trim($stored));
            $this->options->set(OptionNames::CLOUD_WIDGET_SECRET, $this->cipher->encrypt($secret->reveal()), false);

            return $secret;
        }
        try {
            return $this->cipher->decrypt($stored);
        } catch (UndecryptableSecret) {
            return Secret::none();
        }
    }

    /**
     * The names of the stored secrets that no longer decrypt (`siteKey`, `widgetSecret`).
     *
     * @return list<string>
     */
    public function unreadable(): array
    {
        $names = [];
        if ($this->options->has(OptionNames::CLOUD_KEY) && null === $this->siteKey()) {
            $names[] = 'siteKey';
        }
        if ($this->options->has(OptionNames::CLOUD_WIDGET_SECRET) && !$this->widgetSecret()->hasValue()) {
            $names[] = 'widgetSecret';
        }

        return $names;
    }
}
