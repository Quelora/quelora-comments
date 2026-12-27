<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site;

/**
 * Modules of the site configuration (`quelora_settings`, the cloud client's `config` tree) and their defaults
 * (specs/data-model.md §11.2, specs/admin-api.md §4.2).
 *
 * The cloud creates clients with an empty `config`; these are the dashboard's form defaults
 * (`DEFAULT_CONFIG.config` of `quelora-dashboard/src/hooks/useClient.js`), merged under the stored modules so the
 * settings screens never meet a missing module.
 */
final class SiteDefaults
{
    /**
     * Every top-level key the original accepts (`allowedConfigKeys` of `Client.js`); any other is an error.
     */
    public const ALLOWED_MODULES = [
        'login',
        'moderation',
        'toxicity',
        'translation',
        'geolocation',
        'cors',
        'language',
        'entityConfig',
        'captcha',
        'authWidget',
        'giphy',
        // The plugin's own (decision D89): the administrator's following switch.
        'followers',
        // The plugin's own (decision D133): embeds and code highlighting.
        'richContent',
        // The plugin's own (decision D146): where the thread is shown.
        'thread',
        // The plugin's own (decision D145): members' social accounts.
        'profiles',
    ];

    /**
     * Modules that are validated and stored. `login` and `cors` are synthetic (identity is WordPress, the widget
     * calls its own origin) and `geolocation` was removed (D48): they are accepted, then discarded.
     */
    public const STORED_MODULES = [
        'moderation',
        'toxicity',
        'translation',
        'language',
        'captcha',
        'authWidget',
        'giphy',
        'entityConfig',
        'followers',
        'richContent',
        'thread',
        'profiles',
    ];

    /**
     * Keys of stored modules that are dropped on save and ignored when read: reCAPTCHA Enterprise is out of scope
     * (D29), and the plugin holds no AI key: the moderation asks WordPress's AI Client, whose provider and
     * credentials are set up in Settings → Connectors (WordPress.org review of 2026-12-27). A key that comes with a
     * configuration (the settings API, an import from Quelora Cloud) is never stored; DropModerationApiKey removes
     * the one an earlier version stored.
     */
    public const DISCARDED_KEYS = [
        'captcha' => ['credentialsJson', 'projectID'],
        'moderation' => ['apiKey', 'apiKeyCipher'],
    ];

    /**
     * Legacy top-level keys the original removes silently before validating (`pre('validate')` of `Client.js`).
     */
    public const LEGACY_KEYS = ['modeDiscovery', 'discoveryDataUrl'];

    /**
     * Module defaults, in the order the admin API returns them. Secrets appear with their plaintext key and `""`.
     */
    public const MODULES = [
        // Synthetic: the values that keep the dialog's own login checks quiet (specs/admin-api.md §4.2).
        'login' => [
            'queloraSession' => false,
            'loginUrl' => '',
            'logoutUrl' => '',
            'registrationUrl' => '',
            'baseUrl' => '',
            'providers' => [],
            'providerDetails' => [],
        ],
        'moderation' => [
            'enabled' => false,
            // `provider` and `apiKey` are kept for Quelora Cloud's client document, which has them: here the
            // provider chooses nothing and the key is always empty (DISCARDED_KEYS).
            'provider' => 'OpenAI',
            'apiKey' => '',
            'configJson' => '',
            'prompt' => '',
            // The plugin's own (decision D24): refuse a comment when the provider gives no verdict.
            'failClosed' => false,
            // The plugin's own (specs/frontend-moderation.md §3.2): moderators keep moderation from the thread while
            // AI moderation is on.
            'threadModeration' => false,
        ],
        'toxicity' => [
            'enabled' => false,
            'provider' => 'Perspective',
            'thresholds' => [
                'toxicity' => 0.8,
                'severe_toxicity' => 0.8,
                'obscene' => 0.8,
                'threat' => 0.8,
                'insult' => 0.8,
                'identity_attack' => 0.8,
            ],
            'providerDetails' => [
                'Perspective' => ['apiKey' => '', 'url' => ''],
                'Detoxifi' => ['apiKey' => '', 'url' => ''],
            ],
        ],
        'translation' => [
            'enabled' => false,
            'provider' => 'Google Translate',
            'apiKey' => '',
            'configJson' => '',
        ],
        'language' => [
            'enabled' => false,
            'provider' => '',
            'apiKey' => '',
        ],
        // Synthetic, like login.
        'cors' => [
            'enabled' => false,
            'allowedOrigins' => [],
        ],
        'captcha' => [
            'enabled' => false,
            'provider' => 'turnstile',
            'siteKey' => '',
            'secretKey' => '',
            // Never stored (reCAPTCHA Enterprise is out of scope); returned so the form keeps its default.
            'credentialsJson' => '{}',
        ],
        'authWidget' => [
            'enabled' => false,
            'selector' => '',
            'position' => 'inside',
        ],
        'giphy' => [
            'apiKey' => '',
            'searchUrl' => '',
            'trendingUrl' => '',
        ],
        // Deterministic placement: the plugin renders the anchors itself (D17).
        'entityConfig' => [
            'selector' => 'article',
            'entityIdAttribute' => 'href',
            'goTo' => false,
            'hrefAttribute' => 'href',
            'interactionPlacement' => [
                'position' => 'after',
                'relativeTo' => '.article-actions',
                'deterministic' => true,
            ],
        ],
        // The plugin's own (decision D89): "Members can follow each other".
        'followers' => [
            'enabled' => true,
        ],
        // The plugin's own (decision D133, plan specs/rich-content.md §6.1): click-to-load embeds per provider and
        // code highlighting. TikTok is off by default (most hosts and telemetry, no privacy mode).
        'richContent' => [
            'embeds' => [
                'youtube' => true,
                'vimeo' => true,
                'spotify' => true,
                'soundcloud' => true,
                'tiktok' => false,
            ],
            'codeHighlighting' => true,
        ],
        // The plugin's own (decision D146, plan specs/inline-thread.md §13): "Show comments" in the panel (drawer)
        // everywhere, or in the page below the post on desktop widths (`inline_desktop`), where the comments list
        // scrolls inside a box of at most `inlineMaxHeight` CSS pixels.
        'thread' => [
            'display' => ThreadSettings::DRAWER,
            'inlineMaxHeight' => ThreadSettings::INLINE_MAX_HEIGHT,
        ],
        // The plugin's own (decision D145, plan specs/social-accounts.md §3.1): members' social accounts, off, and
        // every network off until the administrator checks it.
        'profiles' => [
            'socialLinks' => [
                'enabled' => false,
                'networks' => [
                    'instagram' => false,
                    'x' => false,
                    'tiktok' => false,
                    'youtube' => false,
                    'linkedin' => false,
                    'website' => false,
                    'whatsapp' => false,
                ],
                'eligibility' => ProfilesSettings::EVERYONE,
                'minLevel' => 1,
                'minComments' => 5,
            ],
        ],
    ];

    /**
     * Modules whose stored value is ignored: the admin API always returns the synthetic default.
     */
    public const SYNTHETIC_MODULES = ['login', 'cors'];
}
