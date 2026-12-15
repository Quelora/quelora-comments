<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site;

use Quelora\Comments\Infrastructure\Settings\ConfigTree;

/**
 * Where secrets live in the site configuration, and the key their cipher is stored under.
 *
 * The list is the original pre-save hook's (`Client.js`, specs/admin-api.md §5.1) restricted to the stored
 * modules, plus `language.apiKey`, which the original left in plain text (Defect D12) and is encrypted here.
 * `captcha.credentialsJson` is a secret in the original but is never stored (SiteDefaults::DISCARDED_KEYS).
 */
final class SecretFields
{
    /**
     * Secrets at fixed paths.
     */
    private const FIXED = [
        ['moderation', 'apiKey'],
        ['translation', 'apiKey'],
        ['language', 'apiKey'],
        ['toxicity', 'apiKey'],
        ['captcha', 'secretKey'],
        ['giphy', 'apiKey'],
    ];

    /**
     * Suffix of the key that holds a secret's cipher, next to the secret's own key.
     */
    public const CIPHER_SUFFIX = 'Cipher';

    /**
     * The secret paths of a configuration tree: the fixed ones, plus `toxicity.providerDetails.<provider>.apiKey` for
     * every provider object the tree holds (the original encrypts the key of any provider, not only the two known).
     *
     * @param array<mixed> $tree A `config` tree, stored or submitted.
     *
     * @return list<list<string>>
     */
    public static function in(array $tree): array
    {
        $paths = self::FIXED;
        $providers = ConfigTree::get($tree, ['toxicity', 'providerDetails']);
        if (is_array($providers)) {
            foreach ($providers as $provider => $details) {
                if (is_array($details)) {
                    $paths[] = ['toxicity', 'providerDetails', (string) $provider, 'apiKey'];
                }
            }
        }

        return $paths;
    }

    /**
     * Path of the cipher of the secret at $path: the same object, key suffixed with `Cipher`.
     *
     * @param list<string> $path
     *
     * @return list<string>
     */
    public static function cipherPath(array $path): array
    {
        $key = array_pop($path) . self::CIPHER_SUFFIX;
        $path[] = $key;

        return $path;
    }

    /**
     * Dotted form of a path, for keys of status maps and messages (provider names never contain dots).
     *
     * @param list<string> $path
     */
    public static function name(array $path): string
    {
        return implode('.', $path);
    }
}
