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
 * A `moderation` module with its API key in plaintext, for the moderation service, which sends it to the provider.
 *
 * The module comes as the browser sees it (decision D46): a stored key is the mask, which stands for the stored key.
 * A stored key that cannot be decrypted counts as missing. The result is server-side only: never answer it, never
 * log it.
 */
final class ModerationSecrets
{
    /**
     * The saved module, for the comment pipeline.
     *
     * @return array<mixed>
     */
    public static function saved(SiteSettings $settings): array
    {
        return self::revealed($settings->module('moderation'), $settings);
    }

    /**
     * A module (the saved one, or the settings form's for its test) with the mask replaced by the stored key.
     *
     * @param array<mixed> $config
     * @return array<mixed>
     */
    public static function revealed(array $config, SiteSettings $settings): array
    {
        if (!Secret::isMask(ConfigTree::get($config, ['apiKey']))) {
            return $config;
        }
        try {
            $plaintext = $settings->secret('moderation', 'apiKey')->reveal();
        } catch (UndecryptableSecret $unreadable) {
            $plaintext = '';
        }

        return ConfigTree::with($config, ['apiKey'], $plaintext);
    }
}
