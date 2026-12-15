<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site;

use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;

/**
 * The `giphy` module: the site's own Giphy key, proxied by the plugin (D35). There is no `enabled` flag: GIFs are
 * switched on by `postConfig.comments.allowGif`, and without a key GIF search is off.
 */
final class GiphySettings extends ModuleSection
{
    /**
     * The Giphy API key.
     *
     * @throws UndecryptableSecret When the stored key cannot be decrypted.
     */
    public function apiKey(): Secret
    {
        return $this->secret('apiKey');
    }

    /**
     * Override of the search endpoint; `""` for Giphy's own.
     */
    public function searchUrl(): string
    {
        return $this->string(['searchUrl']);
    }

    /**
     * Override of the trending endpoint; `""` for Giphy's own.
     */
    public function trendingUrl(): string
    {
        return $this->string(['trendingUrl']);
    }
}
