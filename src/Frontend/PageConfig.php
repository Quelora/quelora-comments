<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Frontend;

use Quelora\Comments\Api\Public\WidgetConfig;
use Quelora\Comments\Cloud\CloudWidget;
use Quelora\Comments\Domain\Identity\ApiIssuer;
use Quelora\Comments\Domain\Identity\TokenMintEndpoint;
use Quelora\Comments\Domain\Profiles\InterfaceLanguage;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Settings\ClientId;

/**
 * The two objects the page gives the browser (specs/widget-integration.md §5.3, §5.4): `window.QUELORA_CONFIG`, the
 * widget's inline configuration, and `window.QUELORA_BOOT`, what the plugin's loader needs to load it.
 *
 * Both are identical for every visitor (decision D3): no token, no nonce, no user data, so a page cache may serve the
 * page to anyone. Identity arrives later, from the mint endpoint, through the loader.
 *
 * The widget runs from the site alone; every default of the build that points elsewhere is replaced here:
 *
 * - `bootstrapConfig` (widget change W5) is the `GET /config` body itself, so the widget applies it without the
 *   request. On shared hosting that request boots WordPress once per visitor and hour, for a body the page already
 *   knows. It also carries the external-session login of decision D1, captcha only when the site enabled it,
 *   geolocation off, no login endpoint and no social providers.
 * - `apiUrl` is the site's REST base; `assetPath` and `workerPath` the vendored build (W1); `assetBaseUrl`, which
 *   only frames avatars of the enterprise gamification, points at the build instead of the cloud.
 * - `serviceWorker.enabled` is true while the `/config` body carries a VAPID key, that is while the administrator has
 *   Web Push on (decision D141); the widget then registers the vendored `sw.js` with the build folder as its scope,
 *   on the page's origin. The P2P relay, tracker and STUN lists of the
 *   enterprise resilience module are emptied, although the community build never reads them.
 * - `emoji` points the picker (W7) at the copy of Emoji Mart vendored with the build (D36): its script, its emoji
 *   data and its labels in the site language, English where Emoji Mart has no translation. Without the data and
 *   label URLs Emoji Mart fetches both from its CDN.
 * - `language.default` is the site language (W6, D13) when the widget ships it, otherwise English (D74), so the
 *   widget does not first request a translation that does not exist; `buildVersion` (W6) is the asset version of
 *   WidgetAssets, the plugin version and the vendored widget build, so a new build never reads the translations an
 *   earlier one cached. The loader's `ver`, the worker URL and the emoji URLs carry the same version.
 * - `notifications.pollNetworkMs` is the light poll of decision D39 (W12), which runs only while the tab is visible.
 *   The `/config` body adds `notifications.newPosts: false` (D89); the widget deep-merges it, so both keys hold.
 * - `comments.deleteWithReplies` lets the author delete a comment that has replies: the API keeps a placeholder over
 *   the replies (decision D28). Without it the widget offers deletion only where it offers editing.
 * - `autoInit` is false (W15): the loader stores the session first and then starts the widget, so the widget never
 *   boots with the previous user's token.
 * - `overrides.entityConfig.shareUsesHref` makes the share action use the anchor's `data-href`, the post's
 *   permalink, while `goTo` stays false (decision D75): sharing a post from a listing shares the post, not the
 *   listing. The widget applies `overrides` over the remote configuration (W5), so the settings cannot drop it.
 *
 * In cloud mode (specs/cloud-mode.md §5.1) the widget talks to the cloud public API instead, with the same `cid`
 * (decision D99), and fetches the cloud's `/config` itself, so there is no `bootstrapConfig`. `serviceWorker.enabled`
 * is true: the widget registers `sw.js` once that `/config` carries the tenant's VAPID key, and subscribes members to
 * the cloud, which sends their push notifications. `configVersion` changes at each mode switch and cloud settings
 * save (CloudConfigVersion), so the widget drops a configuration it cached in the other mode, or before the save
 * (W5b). `overrides` adds what the site owns over the cloud's configuration: the
 * external-session `login` of the `/config` body (WordPress's screens, no providers, decision D1), the deterministic
 * anchors the plugin prints (D17), the profile switches of the WordPress session (D89), and the modules of the
 * vendored build (the cloud's `/config` lists modules of builds the plugin does not ship, which would answer 404).
 * The overrides also turn off what the local body turns off and a cloud client may have on (D128), so the visitors'
 * browsers contact no other service in cloud mode than in local mode: IP geolocation (D48), browser dictation (D35),
 * and the social sign-in providers' ids, whose SDKs the widget would load from Google, Facebook and Apple (members
 * sign in with WordPress, D1; `providerDetails: {}` alone would keep the cloud's ids, since the widget deep-merges).
 * Assets, worker and emoji stay the vendored build. When the cloud reported the gamification module for the tenant
 * (`capabilities.enterpriseModules`, CloudStatus::offersModule()), `overrides.plugins.ui` lists the build's
 * gamification chunk and `assetBaseUrl` is the cloud public API's origin, which serves the members' frames
 * (specs/gamification.md §10.1). The administrator's "Show comments … in the page on desktop"
 * (decision D146) is the site's own display preference, so it applies in cloud mode too: while it is on, `overrides`
 * carries `thread.inlineDesktop: true` and `thread.inlineMaxHeight` (the comments box's maximum height in CSS pixels,
 * as in local mode's body, WidgetConfig), which the cloud's `/config` never sends; while it is off the key is left out.
 * While it is on, in both modes, `overrides.entityConfig.goTo` is `true` too: a listing's comment button leads to the
 * post (its anchor's `data-href`) with `#QUELORA-E-{id}`, where the thread opens in the page on desktop and in the
 * drawer on mobile. The administrator's saved "Navigate to Entity" is not changed, and applies again once the thread
 * goes back to the drawer.
 * The page still holds no credential and nothing of the visitor.
 *
 * Enabled extensions may change the object last, in both modes (specs/gamification.md §11.1 item 5: `assetBaseUrl`
 * for gamification's frames, its chunk in the cloud mode's `overrides.plugins`).
 */
final class PageConfig
{
    /**
     * The social sign-in ids the widget reads, blank: no provider SDK is loaded (cloud mode's `overrides.login`).
     */
    private const NO_PROVIDER_IDS = [
        'Google' => ['clientId' => ''],
        'Facebook' => ['appId' => ''],
        'Apple' => ['clientId' => ''],
        'X' => ['clientId' => ''],
    ];

    /**
     * Notification poll interval in milliseconds (decision D39).
     */
    private const NOTIFICATION_POLL_MS = 120000;

    /** The cloud's enterprise module of gamification (`capabilities.enterpriseModules`). */
    private const GAMIFICATION_MODULE = 'gamification';

    /** The cloud's enterprise module of post surveys. */
    private const SURVEYS_MODULE = 'surveys';

    /** The cloud's enterprise module of a site's sponsored content. */
    private const ADVERTISING_MODULE = 'advertising';

    /**
     * The cloud's enterprise modules that stream notifications in real time (its `features.sse`): `network`, and
     * `liveMode`, which needs the stream.
     */
    private const STREAMING_MODULES = ['network', 'liveMode'];

    /**
     * Elements whose approach loads the widget: the plugin's anchors and the widget's own markers.
     */
    private const TRIGGER_SELECTORS = '.ql-deterministic,[data-entity-anchor]';

    /**
     * The vendored Emoji Mart, relative to the build folder.
     */
    private const EMOJI_PATH = 'vendor/emoji-mart/';

    /**
     * The languages of the vendored Emoji Mart labels (`vendor/emoji-mart/i18n/`): those of the widget's languages
     * that Emoji Mart translates.
     *
     * @var list<string>
     */
    public const EMOJI_LANGUAGES = ['ar', 'de', 'en', 'es', 'fr', 'hi', 'it', 'ja', 'pt', 'ru', 'zh'];

    /**
     * @param ClientId     $clientId The site's client id.
     * @param WidgetConfig $remote   The `GET /config` body.
     * @param WidgetAssets $assets   The vendored build.
     * @param CloudWidget|null $cloud The cloud public API and `configVersion` in cloud mode; null for local mode only.
     * @param ExtensionPoints|null $extensions The enabled extensions' filters of this object; null for none.
     */
    public function __construct(
        private ClientId $clientId,
        private WidgetConfig $remote,
        private WidgetAssets $assets,
        private ?CloudWidget $cloud = null,
        private ?ExtensionPoints $extensions = null
    ) {
    }

    /**
     * `window.QUELORA_CONFIG`.
     *
     * @return array<string, mixed>
     */
    public function widget(): array
    {
        $base = $this->assets->baseUrl();
        $cloudApi = $this->cloud?->apiUrl();

        $config = [
            'cid' => $this->clientId->current(),
            'apiUrl' => $cloudApi ?? untrailingslashit(rest_url(ApiIssuer::REST_NAMESPACE)),
            'assetPath' => $base,
            'workerPath' => $this->assets->workerUrl(),
            'assetBaseUrl' => untrailingslashit($base),
            'buildVersion' => $this->assets->version(),
            'autoInit' => false,
            'language' => ['default' => self::siteLanguage()],
            'serviceWorker' => ['enabled' => false],
            'emoji' => $this->emoji(),
            'comments' => ['deleteWithReplies' => true],
            'notifications' => ['pollNetworkMs' => self::NOTIFICATION_POLL_MS],
        ];
        if (null === $cloudApi) {
            $body = $this->remote->body();
            $config['serviceWorker']['enabled'] = is_string($body['vapid']['publicKey'] ?? null);
            $config += [
                'bootstrapConfig' => $body,
                'overrides' => ['entityConfig' => ['shareUsesHref' => true]],
            ];
        } else {
            // The cloud's `/config` carries the tenant's VAPID key; the widget registers the vendored `sw.js` only
            // with a real key, so the worker stays off until the owner makes a pair in the cloud.
            $config['serviceWorker']['enabled'] = true;
            $config += [
                'configVersion' => $this->cloud->configVersion(),
                'overrides' => [
                    'entityConfig' => ['shareUsesHref' => true, 'interactionPlacement' => ['deterministic' => true]],
                    'login' => ['providerDetails' => self::NO_PROVIDER_IDS] + $this->remote->login(),
                    'profile' => ['allowPasswordChange' => false, 'rememberSession' => false],
                    'plugins' => $this->cloudPlugins(),
                    'geolocation' => WidgetConfig::GEOLOCATION_OFF,
                    'audio' => WidgetConfig::AUDIO_OFF,
                ],
            ];
            // The members' frames of the cloud's gamification are served by the cloud (§10.1).
            $origin = self::origin($cloudApi);
            if (null !== $origin && $this->offersGamification()) {
                $config['assetBaseUrl'] = $origin;
            }
            // The site's own display preference (D146): the cloud's `/config` never sends it.
            $thread = $this->remote->thread();
            if (null !== $thread) {
                $config['overrides']['thread'] = $thread;
            }
        }

        // D146: while the thread is in the page, a listing's comment button leads to the post, whose thread opens
        // there (plan specs/inline-thread.md §7.3). Over the saved value, which stays the administrator's.
        if ($this->remote->inlineDesktop()) {
            $config['overrides']['entityConfig']['goTo'] = true;
        }

        return null === $this->extensions ? $config : $this->extensions->filterPageConfig($config, null !== $cloudApi);
    }

    /**
     * The modules of the vendored build in cloud mode: those of local mode, plus the live mode chunk (D159). The chunk
     * stays inert unless the cloud's `/config` turns `features.sse` on, which it does only for a plan with live mode,
     * and a post is live; listing it whatever the plan keeps a plan change working without a connection test. The
     * gamification chunk is listed when the cloud reported the gamification module (specs/gamification.md §10.1):
     * unlike the live chunk it calls the cloud's `/gamification/*` routes at once, which refuse a tenant without it.
     * The survey chunk is listed when the cloud reported the surveys module; it asks `/surveys/post/:entityId` only
     * when a reader opens the thread of a post whose stats say it has an active survey. The spotlight chunk (the
     * site's sponsored comments) is listed when the cloud reported the advertising module; it asks
     * `/spotlight/request` when a thread's comments are drawn. The real-time notification stream (`extensions/sse.js`
     * and its worker side) is listed when the cloud reported a module that streams (`network` or `liveMode`): it opens
     * `/notifications/stream` as soon as a member is signed in, so without such a module the widget polls.
     *
     * @return array<string, mixed>
     */
    private function cloudPlugins(): array
    {
        $plugins = WidgetConfig::plugins();
        $live = $this->assets->liveModule();
        if (null !== $live) {
            $plugins['ui'][] = $live;
        }
        $gamification = $this->offersGamification() ? $this->assets->gamificationModule() : null;
        if (null !== $gamification) {
            $plugins['ui'][] = $gamification;
        }
        $survey = $this->offersModule(self::SURVEYS_MODULE) ? $this->assets->surveyModule() : null;
        if (null !== $survey) {
            $plugins['ui'][] = $survey;
        }
        $spotlight = $this->offersModule(self::ADVERTISING_MODULE) ? $this->assets->spotlightModule() : null;
        if (null !== $spotlight) {
            $plugins['ui'][] = $spotlight;
        }
        $stream = $this->streamsNotifications() ? $this->assets->sseModules() : null;
        if (null !== $stream) {
            $plugins['ui'][] = $stream['ui'];
            $plugins['worker'][] = $stream['worker'];
        }

        return $plugins;
    }

    /**
     * Whether the cloud reported the gamification module for the tenant.
     */
    private function offersGamification(): bool
    {
        return $this->offersModule(self::GAMIFICATION_MODULE);
    }

    /**
     * Whether the cloud streams the tenant's notifications in real time. Without it the stream client stays out of
     * the page: it would open a stream the cloud refuses, and the widget polls instead.
     */
    private function streamsNotifications(): bool
    {
        foreach (self::STREAMING_MODULES as $module) {
            if ($this->offersModule($module)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the cloud reported an enterprise module for the tenant (`capabilities.enterpriseModules`).
     */
    private function offersModule(string $module): bool
    {
        return null !== $this->cloud && $this->cloud->offersModule($module);
    }

    /**
     * The scheme, host and port of a URL, or null for a URL without them.
     */
    private static function origin(string $url): ?string
    {
        $parts = wp_parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * `window.QUELORA_BOOT`, read by the loader.
     *
     * The mint URL is relative, so the request always goes to the page's own origin, even where the admin area is
     * forced to HTTPS. `nonceUrl` is core's own action that gives a logged-in user the nonce the mint asks for: the
     * page may come from a cache, so it carries no nonce. The cookie path and domain let the loader drop a stale hint.
     *
     * @return array<string, mixed>
     */
    public function loader(): array
    {
        return [
            'base' => $this->assets->baseUrl(),
            'ver' => $this->assets->version(),
            'ajaxUrl' => admin_url('admin-ajax.php', 'relative'),
            'action' => TokenMintEndpoint::ACTION,
            'nonceUrl' => admin_url('admin-ajax.php?action=rest-nonce', 'relative'),
            'hint' => LoginHint::COOKIE,
            'cookiePath' => LoginHint::path(),
            'cookieDomain' => LoginHint::domain(),
            'selectors' => self::TRIGGER_SELECTORS,
        ];
    }

    /**
     * The inline script that defines both objects. The JSON flags escape `<`, `>`, `&` and quotes, so no value can
     * close the script element.
     */
    public function script(): string
    {
        return 'window.QUELORA_CONFIG = ' . self::json($this->widget()) . ";\n"
            . 'window.QUELORA_BOOT = ' . self::json($this->loader()) . ';';
    }

    /**
     * The `emoji` options: the vendored Emoji Mart, versioned like the rest of the build.
     *
     * @return array<string, mixed>
     */
    private function emoji(): array
    {
        $language = self::siteLanguage();
        if (!in_array($language, self::EMOJI_LANGUAGES, true)) {
            $language = 'en';
        }
        $url = fn (string $file): string => $this->assets->baseUrl() . self::EMOJI_PATH . $file
            . '?ver=' . rawurlencode($this->assets->version());

        return [
            'enabled' => true,
            'scriptUrl' => $url('browser.js'),
            'dataUrl' => $url('native.json'),
            'i18nUrl' => $url('i18n/' . $language . '.json'),
        ];
    }

    /**
     * The site language as the widget names its locales, or English when the widget has no translation for it.
     */
    private static function siteLanguage(): string
    {
        return InterfaceLanguage::forLocale(get_locale());
    }

    /**
     * JSON safe to embed in a script element.
     *
     * @param array<string, mixed> $value
     */
    private static function json(array $value): string
    {
        $json = wp_json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return false === $json ? '{}' : $json;
    }
}
