<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public;

use Quelora\Comments\Domain\Comments\Audio\AudioSettings;
use Quelora\Comments\Domain\Identity\WordPressAuthUrls;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Integrations\AiClient\WordPressAiClient;
use Quelora\Comments\Integrations\Giphy\GifSwitch;
use Quelora\Comments\Integrations\WebPush\PushKeys;
use stdClass;

/**
 * The widget's remote configuration, the body of `GET /config` (specs/public-api.md §3, widget-integration.md §1.4,
 * §5.2), built from the site settings for the community build:
 *
 * - `login`: external session (decision D1). The widget sends visitors to the WordPress login, logout and
 *   registration screens instead of showing its own forms; no provider, no login endpoint.
 * - `captcha`, `authWidget`, `entityConfig`: from the settings, through their browser view, which never holds a
 *   secret in plain text (decision D46). A stored `recaptcha` provider is sent as `recaptcha_v3` (W17).
 *   `entityConfig` defaults to the deterministic anchors the plugin prints (decision D17). `language` is sent
 *   empty: the widget never reads it, and its stored module holds an API key.
 * - `comments.allowGif` (decision D35) is the administrator's GIF switch, the site's post default
 *   `postConfig.comments.allowGif` as the original's WordPress integration copied it, and is true only while a
 *   Giphy key is stored: the plugin has no key of its own, and without one the GIF routes answer 503. The key
 *   itself never appears here.
 * - `vapid.publicKey` (decision D141, reversing D34) is the site's VAPID public key while the administrator has Web
 *   Push on, else null; the widget offers its push switch only with a key. It is public by design.
 * - Out-of-scope features answer their "off" values: geolocation (D48), P2P relays.
 * - `audio` (stage 11.3, plan specs/audio-comments.md §3.1) is the site's Settings → Audio: off by default, which
 *   draws no microphone and asks for no permission; the numbers are the site's longest recording and bitrate.
 * - Feature switches of the widget (decision D89) turn off what the plugin does not offer, so the widget shows no
 *   action that cannot work: `followers.enabled` is the administrator's "Members can follow each other" switch
 *   (`config.followers.enabled`, on by default) and `followers.suggestions` is always false (the suggestion engine
 *   is out of scope); `notifications.newPosts` (no new-post notifications); and
 *   `profile.allowPasswordChange` and `profile.rememberSession` (the WordPress session owns both;
 *   `login.profileUrl` links the profile form to the WordPress profile screen instead). The widget deep-merges the
 *   body, so `notifications` keeps the page's `pollNetworkMs`.
 * - `richContent` (decision D133, plan specs/rich-content.md §6.3): the administrator's embed providers and code
 *   highlighting (Settings → Embeds and code), both keys and every provider. The widget renders links of the
 *   providers that are on as click-to-load players and highlights code blocks (W23); without the key (the cloud's
 *   `/config`) it renders comments as before.
 * - `network` (decision D143, widget configuration `network.timeoutMs` and `network.attempts`): a longer timeout and
 *   one retry instead of the widget's 5 s and three attempts. Each request to the site boots WordPress, which on
 *   shared hosting can take seconds under load; a request that timed out may still be running, so repeating it
 *   three times only multiplies that load. Without the key (the cloud's `/config`) the widget keeps its defaults.
 * - `thread` (decision D146, plan specs/inline-thread.md §13 item 2) is sent only while the administrator shows
 *   comments in the page on desktop (Settings → General), as `inlineDesktop: true` and `inlineMaxHeight`, the
 *   "Maximum height of the comments box" in CSS pixels (an integer from 360 to 1200, default 640), within which the
 *   in-page comments list scrolls; the key is left out otherwise, which the widget reads as the drawer.
 *   `configVersion` moves with it, so cached copies refresh.
 * - `moderation.frontend` (decision D144, plan specs/frontend-moderation.md §3): `true` while moderators may moderate
 *   from the thread (always without AI moderation, else when the administrator keeps it); absent otherwise, which the
 *   widget reads as off. It says only that the site offers it: who may moderate comes in the thread's authenticated
 *   answers (`moderator: true`), never here.
 * - `profile.socialLinks` (decision D145, plan specs/social-accounts.md §3.4): `true` while members may add social
 *   accounts to their profile (the switch on and at least one network checked); absent otherwise, which the widget
 *   reads as off. The networks and who may show them are not here: the own profile read carries what the form needs.
 * - The plugin manifest lists no enterprise plugin; the only worker module is the community build's notification
 *   store, which exists in the vendored build (widget-integration.md §4.2, §5.2).
 * - Enabled extensions may change the body (specs/gamification.md §11.1 item 5), before `configVersion` is computed,
 *   so the version moves with what they add; without one the body is the plugin's alone.
 * - `configVersion` (widget change W5) changes with the plugin version and with any change of this body, so a page
 *   that prints the same value lets the widget drop a cached copy as soon as the settings change. It does not
 *   follow the vendored widget build, unlike the asset version (WidgetAssets): the body is built here and does not
 *   depend on the build, and the page prints it whole as `bootstrapConfig`, which the widget applies without
 *   reading or storing a cached copy.
 *
 * The body is the same for every visitor: no user data, no nonce, so browsers and proxies may cache it.
 */
final class WidgetConfig
{
    /**
     * The community build's notification store, which the worker loads by this name (widget-integration.md §5.2).
     */
    private const NOTIFICATION_STORE = [
        'name' => 'ActivitiesWorkerDB',
        'path' => './modules/notifications/activitiesWorker.db.js',
    ];

    /**
     * Geolocation off (D48): with it on, the widget asks a third-party IP geolocation service from the visitor's
     * browser. Cloud mode sends it as an override too (PageConfig, D128).
     */
    public const GEOLOCATION_OFF = ['enabled' => false, 'provider' => 'none', 'apiKey' => ''];

    /**
     * Audio comments and browser dictation off (D35, D89): dictation sends the voice to the browser vendor. Cloud
     * mode sends it as an override (PageConfig, D128); local mode sends the site's settings (audio()).
     */
    public const AUDIO_OFF = [
        'enable_mic_transcription' => false,
        'save_comment_audio' => false,
        'show_mic_button' => false,
    ];

    /**
     * The site's audio comments (plan specs/audio-comments.md §3.1): the site switch draws the microphone, and the
     * transcription switch lets the browser's own speech recognition run. Off, it is AUDIO_OFF with the two numbers.
     *
     * @return array<string, bool|int>
     */
    public static function audio(AudioSettings $site): array
    {
        return $site->forWidget() + ['show_mic_button' => $site->offered];
    }

    /**
     * The widget's network settings for a PHP host (D143): per-attempt timeout in milliseconds and attempts of a read.
     */
    public const NETWORK = ['timeoutMs' => 15000, 'attempts' => 2];

    /**
     * @param SiteSettingsStore   $settings     The site configuration.
     * @param SitePostConfigStore $postDefaults The site's post defaults, which hold the GIF switch.
     * @param WordPressAuthUrls   $urls         The WordPress login, logout, registration and profile screens.
     * @param string              $version      The plugin version, the first part of `configVersion`.
     * @param ExtensionPoints|null $extensions  The enabled extensions' filters of the body; null for none.
     * @param PushKeys|null       $push         The Web Push switch and key; null for push off.
     */
    public function __construct(
        private SiteSettingsStore $settings,
        private SitePostConfigStore $postDefaults,
        private WordPressAuthUrls $urls,
        private string $version,
        private ?ExtensionPoints $extensions = null,
        private ?PushKeys $push = null
    ) {
    }

    /**
     * The `/config` body. Empty JSON objects are stdClass instances, so they encode as `{}` rather than `[]`.
     *
     * @return array<string, mixed>
     */
    public function body(): array
    {
        $body = $this->withoutVersion();
        $body['configVersion'] = $this->versionOf($body);

        return $body;
    }

    /**
     * The `configVersion` the body carries, for the page script that prints the same value (W5).
     */
    public function version(): string
    {
        return $this->versionOf($this->withoutVersion());
    }

    /**
     * Every key but `configVersion`: the original's in its order, then the feature switches (D89), then what the
     * enabled extensions change (a `plugins.ui` entry, for example).
     *
     * @return array<string, mixed>
     */
    private function withoutVersion(): array
    {
        $body = $this->core();

        return null === $this->extensions ? $body : $this->extensions->filterConfig($body);
    }

    /**
     * The body as the plugin builds it without extensions.
     *
     * @return array<string, mixed>
     */
    private function core(): array
    {
        $settings = $this->settings->load();
        $browser = $settings->forBrowser();
        $captcha = $settings->captcha();

        $body = [
            'login' => $this->login(),
            'captcha' => [
                'enabled' => $captcha->enabled(),
                'provider' => self::widgetCaptchaProvider($captcha->provider()),
                'siteKey' => $captcha->siteKey(),
            ],
            'geolocation' => self::GEOLOCATION_OFF,
            'authWidget' => self::object($browser['authWidget'] ?? []),
            'language' => new stdClass(),
            'entityConfig' => self::object($browser['entityConfig'] ?? []),
            'features' => new stdClass(),
            'audio' => self::audio(AudioSettings::site($this->postDefaults->current())),
            'comments' => ['allowGif' => GifSwitch::ready($this->postDefaults->current(), $settings->giphy())],
            'vapid' => ['publicKey' => $this->push?->publicKey()],
            'nostr' => ['relays' => []],
            'plugins' => self::plugins(),
            'followers' => ['enabled' => $settings->followers()->enabled(), 'suggestions' => false],
            'notifications' => ['newPosts' => false],
            'profile' => ['allowPasswordChange' => false, 'rememberSession' => false],
            'richContent' => $settings->richContent()->forWidget(),
            'network' => self::NETWORK,
        ];
        // Absent = off (specs/frontend-moderation.md §3.3): the cloud's `/config` has no such key.
        if ($settings->moderation()->threadModerationOn(WordPressAiClient::present())) {
            $body['moderation'] = ['frontend' => true];
        }
        $thread = $settings->thread()->forWidget();
        if (null !== $thread) {
            $body['thread'] = $thread;
        }
        // Absent = off (plan specs/social-accounts.md §3.4).
        if ($settings->profiles()->socialLinksOn()) {
            $body['profile']['socialLinks'] = true;
        }

        return $body;
    }

    /**
     * Whether the administrator shows the thread in the page on desktop widths (decision D146). Read by the page in
     * both modes: cloud mode sends `thread` as an override (PageConfig), and the anchor prints the page container
     * (AnchorPlacement).
     */
    public function inlineDesktop(): bool
    {
        return $this->settings->load()->thread()->inlineDesktop();
    }

    /**
     * The `thread` key while the administrator shows the thread in the page on desktop (D146): `inlineDesktop: true`
     * and the comments box's `inlineMaxHeight`; null otherwise, when the key is left out. Cloud mode sends it as an
     * override (PageConfig), since the cloud's `/config` never sends it.
     *
     * @return array{inlineDesktop: true, inlineMaxHeight: int}|null
     */
    public function thread(): ?array
    {
        return $this->settings->load()->thread()->forWidget();
    }

    /**
     * The modules the widget loads: the vendored community build has no UI module and one worker module, the
     * notification store. Cloud mode sends it as an override (PageConfig), since the cloud's `/config` lists modules
     * of builds the plugin does not ship.
     *
     * @return array{ui: list<array{name: string, path: string}>, worker: list<array{name: string, path: string}>}
     */
    public static function plugins(): array
    {
        return ['ui' => [], 'worker' => [self::NOTIFICATION_STORE]];
    }

    /**
     * The `login` object of external-session mode. `registerUrl` is the key the widget reads (W13 also accepts the
     * dashboard's `registrationUrl`); it is left out when registration is closed, so the widget shows no link.
     * `profileUrl` is the WordPress profile screen, linked from the profile form in place of its password section
     * (D89). Like the other login keys it travels in this body, which the page prints as `bootstrapConfig`; in cloud
     * mode the page prints the same object in `overrides`, over the cloud's own configuration (PageConfig).
     *
     * @return array<string, mixed>
     */
    public function login(): array
    {
        $login = [
            'queloraSession' => false,
            'providers' => [],
            'baseUrl' => '',
            'loginUrl' => $this->urls->login(),
            'logoutUrl' => $this->urls->logout(),
            'providerDetails' => new stdClass(),
            'profileUrl' => $this->urls->profile(),
        ];
        $registration = $this->urls->registration();
        if (null !== $registration) {
            $login['registerUrl'] = $registration;
        }

        return $login;
    }

    /**
     * The widget's name for a stored captcha provider. The plugin verifies `recaptcha` as classic reCAPTCHA v3
     * (decision D29), which the widget loads as `recaptcha_v3` (widget change W17); its own `recaptcha` is reCAPTCHA
     * Enterprise, whose tokens classic siteverify does not accept. Other values pass unchanged.
     */
    private static function widgetCaptchaProvider(string $provider): string
    {
        return 'recaptcha' === $provider ? 'recaptcha_v3' : $provider;
    }

    /**
     * The plugin version and a short hash of the body.
     *
     * @param array<string, mixed> $body
     */
    private function versionOf(array $body): string
    {
        return $this->version . '-' . substr(md5((string) wp_json_encode($body)), 0, 8);
    }

    /**
     * A settings module as a JSON object, `{}` when empty.
     *
     * @param mixed $module
     * @return array<mixed>|stdClass
     */
    private static function object(mixed $module): array|stdClass
    {
        return is_array($module) && [] !== $module ? $module : new stdClass();
    }
}
