<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Giphy;

use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;
use Quelora\Comments\Infrastructure\Settings\Site\GiphySettings;

/**
 * Whether GIFs are on (decision D35). The administrator's switch is the site's post default
 * `postConfig.comments.allowGif` (Settings → GIF), the value the original's WordPress integration copied into the
 * widget's configuration; there is no `enabled` flag in the `giphy` module. The plugin has no key of its own, so the
 * widget gets `comments.allowGif: true` only when the switch is on and a key is stored (ready()).
 */
final class GifSwitch
{
    /**
     * Whether the administrator switched GIFs on.
     *
     * @param array<mixed> $postDefaults The site's post defaults (SitePostConfigStore::current()).
     */
    public static function on(array $postDefaults): bool
    {
        $comments = $postDefaults['comments'] ?? null;

        return is_array($comments) && true === ($comments['allowGif'] ?? null);
    }

    /**
     * Whether a Giphy key is stored and can be decrypted. The key itself is not returned.
     */
    public static function hasKey(GiphySettings $giphy): bool
    {
        try {
            return $giphy->apiKey()->hasValue();
        } catch (UndecryptableSecret) {
            return false;
        }
    }

    /**
     * Whether the widget may show the GIF picker: the switch is on and a key is stored.
     *
     * @param array<mixed> $postDefaults The site's post defaults.
     */
    public static function ready(array $postDefaults, GiphySettings $giphy): bool
    {
        return self::on($postDefaults) && self::hasKey($giphy);
    }
}
