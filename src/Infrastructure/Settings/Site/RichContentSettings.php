<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site;

/**
 * The `richContent` module, a plugin addition to the cloud's `config` tree (decision D133, plan
 * specs/rich-content.md §6): which services' links show as click-to-load players in comments (Settings → Embeds and
 * code), and whether fenced code blocks are highlighted. Defaults: YouTube, Vimeo, Spotify and SoundCloud on, TikTok
 * off, highlighting on, also for sites that saved their settings before the module existed.
 *
 * The widget renders both from `/config` (`richContent`); the site itself never contacts a provider.
 */
final class RichContentSettings extends ModuleSection
{
    /**
     * The providers, in the order of the settings screen and `/config`.
     */
    public const PROVIDERS = ['youtube', 'vimeo', 'spotify', 'soundcloud', 'tiktok'];

    /**
     * Each provider's switch. Only a boolean counts: a value of another type, written around the validators, falls
     * back to the default.
     *
     * @return array<string, bool> Provider => on, every provider, in PROVIDERS order.
     */
    public function embeds(): array
    {
        $defaults = SiteDefaults::MODULES['richContent']['embeds'];
        $embeds = [];
        foreach (self::PROVIDERS as $provider) {
            $embeds[$provider] = $this->flag(['embeds', $provider], $defaults[$provider]);
        }

        return $embeds;
    }

    /**
     * Whether fenced code blocks are highlighted.
     */
    public function codeHighlighting(): bool
    {
        return $this->flag(['codeHighlighting'], SiteDefaults::MODULES['richContent']['codeHighlighting']);
    }

    /**
     * The module as `/config` sends it: both keys, every provider.
     *
     * @return array{embeds: array<string, bool>, codeHighlighting: bool}
     */
    public function forWidget(): array
    {
        return ['embeds' => $this->embeds(), 'codeHighlighting' => $this->codeHighlighting()];
    }
}
