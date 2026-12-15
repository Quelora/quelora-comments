<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site;

use Closure;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;
use Quelora\Comments\Infrastructure\Settings\ConfigTree;

/**
 * The site configuration as stored in `quelora_settings`, read through its defaults.
 *
 * Secrets are write-only (D46): no method returns one as a string. The browser view replaces each with the mask,
 * and server-side code receives Secret objects, whose plaintext only Secret::reveal() gives.
 */
final class SiteSettings
{
    /**
     * Decrypted secrets and decryption failures, by dotted path, so that each cipher is decrypted once.
     *
     * @var array<string, Secret|UndecryptableSecret>
     */
    private array $secrets = [];

    /**
     * @param array<mixed> $stored The stored tree: modules with `…Cipher` keys in place of secrets.
     */
    public function __construct(private array $stored, private SecretCipher $cipher)
    {
    }

    /**
     * The complete `config` tree for the admin API: every module with its defaults, `login` and `cors` synthetic,
     * and every secret replaced by the mask when it is stored, by `""` when it is not or cannot be decrypted (so the
     * settings screen asks for it again).
     *
     * @return array<string, array<mixed>>
     */
    public function forBrowser(): array
    {
        $tree = $this->mergedTree();
        foreach (SecretFields::in($tree) as $path) {
            $cipherPath = SecretFields::cipherPath($path);
            // A secret slot appears when its module has it (defaults included) or a cipher is stored for it, so the
            // legacy flat `toxicity.apiKey` is only returned to sites that still have one.
            if (ConfigTree::has($tree, $path) || ConfigTree::has($tree, $cipherPath)) {
                $tree = ConfigTree::with($tree, $path, $this->secretOrNone($path)->masked());
            }
            $tree = ConfigTree::without($tree, $cipherPath);
        }

        return $tree;
    }

    /**
     * The configuration for a migration package's `client.json` (specs/data-model.md §15.3): every module with its
     * defaults except the synthetic `login` and `cors` (the cloud sets them when the site connects, D12), each secret
     * as a Secret under its own key (Secret::none() when not stored) and no cipher. The export reveals them when it
     * writes the file, since the cloud encrypts them with its own key on import: the one place a stored secret leaves
     * the server in plain text, inside a package that only administrators can download. Like every other method here,
     * this one gives no plaintext (D46). A secret that cannot be decrypted is empty and named in `unreadable`.
     *
     * @return array{config: array<string, array<mixed>>, unreadable: list<string>}
     */
    public function forExport(): array
    {
        $tree = $this->mergedTree();
        foreach (SiteDefaults::SYNTHETIC_MODULES as $synthetic) {
            unset($tree[$synthetic]);
        }
        $unreadable = [];
        foreach (SecretFields::in($tree) as $path) {
            $cipherPath = SecretFields::cipherPath($path);
            if (ConfigTree::has($tree, $path) || ConfigTree::has($tree, $cipherPath)) {
                $secret = $this->lookup($path);
                if ($secret instanceof UndecryptableSecret) {
                    $unreadable[] = SecretFields::name($path);
                }
                $tree = ConfigTree::with($tree, $path, $secret instanceof Secret ? $secret : Secret::none());
            }
            $tree = ConfigTree::without($tree, $cipherPath);
        }

        return ['config' => $tree, 'unreadable' => $unreadable];
    }

    /**
     * Whether each secret is stored and readable, by dotted path: the `hasValue` flags of D46.
     *
     * @return array<string, bool>
     */
    public function secretFlags(): array
    {
        $flags = [];
        foreach (SecretFields::in($this->mergedTree()) as $path) {
            $flags[SecretFields::name($path)] = $this->secretOrNone($path)->hasValue();
        }

        return $flags;
    }

    /**
     * Dotted paths of the stored secrets that cannot be decrypted (the key changed); the settings screen lists them
     * and asks for them again (specs/data-model.md §11.1).
     *
     * @return list<string>
     */
    public function unreadableSecrets(): array
    {
        $unreadable = [];
        foreach (SecretFields::in($this->mergedTree()) as $path) {
            if ($this->lookup($path) instanceof UndecryptableSecret) {
                $unreadable[] = SecretFields::name($path);
            }
        }

        return $unreadable;
    }

    /**
     * One secret, for server-side code; Secret::none() when it is not stored.
     *
     * @param string ...$path For example `'moderation', 'apiKey'`.
     *
     * @throws UndecryptableSecret When the stored cipher cannot be decrypted.
     */
    public function secret(string ...$path): Secret
    {
        $result = $this->lookup(array_values($path));
        if ($result instanceof UndecryptableSecret) {
            throw $result;
        }

        return $result;
    }

    /**
     * One module as the browser may see it (secrets masked), for passing through to the widget configuration.
     *
     * @return array<mixed>
     */
    public function module(string $name): array
    {
        return $this->forBrowser()[$name] ?? [];
    }

    /**
     * LLM moderation settings.
     */
    public function moderation(): ModerationSettings
    {
        return new ModerationSettings($this->merged('moderation'), $this->secretReader('moderation'));
    }

    /**
     * Toxicity scoring settings.
     */
    public function toxicity(): ToxicitySettings
    {
        return new ToxicitySettings($this->merged('toxicity'), $this->secretReader('toxicity'));
    }

    /**
     * Captcha settings.
     */
    public function captcha(): CaptchaSettings
    {
        return new CaptchaSettings($this->merged('captcha'), $this->secretReader('captcha'));
    }

    /**
     * GIF search settings.
     */
    public function giphy(): GiphySettings
    {
        return new GiphySettings($this->merged('giphy'), $this->secretReader('giphy'));
    }

    /**
     * Comment translation settings.
     */
    public function translation(): TranslationSettings
    {
        return new TranslationSettings($this->merged('translation'), $this->secretReader('translation'));
    }

    /**
     * Language detection settings.
     */
    public function language(): LanguageSettings
    {
        return new LanguageSettings($this->merged('language'), $this->secretReader('language'));
    }

    /**
     * The following switch (decision D89).
     */
    public function followers(): FollowersSettings
    {
        return new FollowersSettings($this->merged('followers'), $this->secretReader('followers'));
    }

    /**
     * Embeds and code highlighting (decision D133).
     */
    public function richContent(): RichContentSettings
    {
        return new RichContentSettings($this->merged('richContent'), $this->secretReader('richContent'));
    }

    /**
     * Where the comment thread is shown (decision D146).
     */
    public function thread(): ThreadSettings
    {
        return new ThreadSettings($this->merged('thread'), $this->secretReader('thread'));
    }

    /**
     * Members' social accounts (decision D145).
     */
    public function profiles(): ProfilesSettings
    {
        return new ProfilesSettings($this->merged('profiles'), $this->secretReader('profiles'));
    }

    /**
     * Reads the secrets of one module on demand, so that a section whose secret cannot be decrypted still answers
     * every other question.
     *
     * @return Closure(string ...): Secret Takes the path inside the module, for example `'apiKey'`.
     */
    private function secretReader(string $module): Closure
    {
        return fn (string ...$path): Secret => $this->secret($module, ...$path);
    }

    /**
     * A module's defaults with the stored module merged over them; synthetic modules are always their default.
     *
     * @return array<mixed>
     */
    private function merged(string $name): array
    {
        $default = SiteDefaults::MODULES[$name] ?? [];
        $stored = $this->stored[$name] ?? null;
        if (in_array($name, SiteDefaults::SYNTHETIC_MODULES, true) || !is_array($stored)) {
            return $default;
        }

        return ConfigTree::merge($default, $stored);
    }

    /**
     * @return array<string, array<mixed>>
     */
    private function mergedTree(): array
    {
        $tree = [];
        foreach (array_keys(SiteDefaults::MODULES) as $name) {
            $tree[$name] = $this->merged($name);
        }

        return $tree;
    }

    /**
     * A secret, with an unreadable one counted as absent.
     *
     * @param list<string> $path
     */
    private function secretOrNone(array $path): Secret
    {
        $result = $this->lookup($path);

        return $result instanceof Secret ? $result : Secret::none();
    }

    /**
     * Decrypts the cipher stored for the secret at $path, once.
     *
     * Only the cipher counts: a plaintext value at the secret's own key (never written by this plugin) is ignored,
     * so it can neither be used nor shown.
     *
     * @param list<string> $path
     */
    private function lookup(array $path): Secret|UndecryptableSecret
    {
        $name = SecretFields::name($path);
        if (!array_key_exists($name, $this->secrets)) {
            $cipher = ConfigTree::get($this->stored, SecretFields::cipherPath($path));
            try {
                $this->secrets[$name] = is_string($cipher) && '' !== $cipher
                    ? $this->cipher->decrypt($cipher)
                    : Secret::none();
            } catch (UndecryptableSecret $e) {
                $this->secrets[$name] = $e;
            }
        }

        return $this->secrets[$name];
    }
}
