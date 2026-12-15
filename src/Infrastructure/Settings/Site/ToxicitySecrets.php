<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site;

use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;
use Quelora\Comments\Infrastructure\Settings\ConfigTree;

/**
 * A `toxicity` module with its API keys in plaintext, for the toxicity service, which sends them to the provider.
 *
 * The module comes as the browser sees it (decision D46): each stored key is the mask. The mask stands for the
 * stored key: the legacy flat `apiKey` and every `providerDetails.<provider>.apiKey`. A stored key that cannot be
 * decrypted counts as missing. The result is server-side only: never answer it, never log it.
 */
final class ToxicitySecrets
{
    /**
     * The saved module, for the comment pipeline.
     *
     * @return array<mixed>
     */
    public static function saved(SiteSettings $settings): array
    {
        return self::revealed($settings->module('toxicity'), $settings);
    }

    /**
     * A module (the saved one, or the settings form's for its test) with each mask replaced by the stored key.
     *
     * @param array<mixed> $config
     * @return array<mixed>
     */
    public static function revealed(array $config, SiteSettings $settings): array
    {
        $config = self::withStored($config, ['apiKey'], $settings);
        $details = $config['providerDetails'] ?? null;
        if (is_array($details)) {
            foreach (array_keys($details) as $provider) {
                $config = self::withStored($config, ['providerDetails', (string) $provider, 'apiKey'], $settings);
            }
        }

        return $config;
    }

    /**
     * Replaces the mask at a path of the module with the stored key (`""` when none can be read).
     *
     * @param array<mixed> $config
     * @param list<string> $path
     * @return array<mixed>
     */
    private static function withStored(array $config, array $path, SiteSettings $settings): array
    {
        if (!Secret::isMask(ConfigTree::get($config, $path))) {
            return $config;
        }
        try {
            $plaintext = $settings->secret('toxicity', ...$path)->reveal();
        } catch (UndecryptableSecret $unreadable) {
            $plaintext = '';
        }

        return ConfigTree::with($config, $path, $plaintext);
    }
}
