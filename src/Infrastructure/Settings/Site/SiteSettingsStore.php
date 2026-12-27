<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site;

use Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable;
use Quelora\Comments\Infrastructure\Crypto\InvalidEncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Settings\ConfigTree;
use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\JsonOption;
use Quelora\Comments\Infrastructure\Settings\JsValue;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;
use Quelora\Comments\Infrastructure\Settings\Site\Rules\ThreadRules;

/**
 * Option `quelora_settings`: the site configuration (the cloud client's `config` tree, in-scope modules only),
 * stored as JSON with every secret encrypted under `<key>Cipher` (specs/data-model.md §11).
 */
final class SiteSettingsStore
{
    private JsonOption $option;

    public function __construct(OptionStore $options, private SecretCipher $cipher)
    {
        $this->option = new JsonOption($options, OptionNames::SETTINGS);
    }

    /**
     * The stored configuration.
     */
    public function load(): SiteSettings
    {
        return new SiteSettings($this->stored(), $this->cipher);
    }

    /**
     * Validates and saves a `config` tree sent by the settings screens, which replaces the stored one.
     *
     * Like the original, every module is replaced by what was sent, and a module left out is reset to its defaults.
     * Secrets follow D46: the mask keeps the stored cipher, `""` (or no value) clears it, anything else is the new
     * secret and is encrypted. The mask is refused for a key whose URL changes (SecretEndpoints, finding S-12).
     * Ciphers sent by the client are never stored, and the discarded modules and keys (SiteDefaults) are dropped.
     *
     * @param array<mixed> $config Decoded JSON object.
     *
     * @throws InvalidSettings      With the original message; nothing is saved.
     * @throws InvalidEncryptionKey When a secret must be encrypted and the configured key is malformed.
     * @throws CryptoUnavailable    When a secret must be encrypted and OpenSSL is missing.
     */
    public function save(array $config): SiteSettings
    {
        $config = SiteConfigRules::withoutLegacyKeys($config);
        SiteConfigRules::check($config);

        $next = [];
        foreach (SiteDefaults::STORED_MODULES as $name) {
            $module = $config[$name] ?? null;
            if (is_array($module)) {
                $next[$name] = array_diff_key($module, array_flip(SiteDefaults::DISCARDED_KEYS[$name] ?? []));
            }
        }
        $stored = $this->stored();
        SecretEndpoints::check($next, $stored);
        $next = $this->encryptSecrets($next, $stored);

        $this->option->write($next);

        return new SiteSettings($next, $this->cipher);
    }

    /**
     * Validates and saves the `thread` module alone, keeping every other stored module: the site's display preference
     * (decision D146), which cloud mode keeps in the local tree because the cloud's `config` has no such module
     * (CloudSettings).
     *
     * @param array<mixed> $module The `thread` module sent by the settings screens.
     *
     * @throws InvalidSettings With the module's message; nothing is saved.
     */
    public function saveThread(array $module): SiteSettings
    {
        (new ThreadRules())->check($module);
        $stored = $this->stored();
        $stored['thread'] = $module;
        $this->option->write($stored);

        return new SiteSettings($stored, $this->cipher);
    }

    /**
     * The stored tree without the keys the plugin no longer keeps (SiteDefaults::DISCARDED_KEYS), so that a site
     * whose upgrade has not run yet neither uses nor shows nor exports them.
     *
     * @return array<mixed>
     */
    private function stored(): array
    {
        $stored = $this->option->read();
        foreach (SiteDefaults::DISCARDED_KEYS as $module => $keys) {
            if (is_array($stored[$module] ?? null)) {
                $stored[$module] = array_diff_key($stored[$module], array_flip($keys));
            }
        }

        return $stored;
    }

    /**
     * Moves every submitted secret to its cipher key.
     *
     * @param array<mixed> $next   Modules to store, secrets in plain text or masked.
     * @param array<mixed> $stored The stored tree, whose ciphers the mask keeps.
     *
     * @return array<mixed>
     *
     * @throws InvalidSettings When a secret is neither a string nor empty.
     */
    private function encryptSecrets(array $next, array $stored): array
    {
        foreach (SecretFields::in($next) as $path) {
            $cipherPath = SecretFields::cipherPath($path);
            $value = ConfigTree::get($next, $path);
            $next = ConfigTree::without(ConfigTree::without($next, $path), $cipherPath);

            if (Secret::isMask($value)) {
                $kept = ConfigTree::get($stored, $cipherPath);
                if (is_string($kept) && '' !== $kept) {
                    $next = ConfigTree::with($next, $cipherPath, $kept);
                }
                continue;
            }
            if (is_string($value) && '' !== $value) {
                $next = ConfigTree::with($next, $cipherPath, $this->cipher->encrypt($value));
                continue;
            }
            if (JsValue::truthy($value)) {
                // The original's encrypt() throws this for a truthy non-string secret.
                throw InvalidSettings::because('Text to encrypt must be a non-empty string');
            }
        }

        return $next;
    }
}
