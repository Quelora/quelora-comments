<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Admin;

use Quelora\Comments\Api\Admin\Settings\ClientsController;
use Quelora\Comments\Api\Admin\Settings\JsonObjects;
use Quelora\Comments\Api\Admin\Settings\QuickSetupController;
use Quelora\Comments\Cloud\Http\CloudClient;
use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Cloud\Http\TransportCipher;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Settings\ConfigTree;
use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\JsValue;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigRules;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SecretEndpoints;
use Quelora\Comments\Infrastructure\Settings\Site\SecretFields;
use Quelora\Comments\Infrastructure\Settings\Site\SiteConfigRules;
use Quelora\Comments\Infrastructure\Settings\Site\SiteDefaults;
use Quelora\Comments\Infrastructure\Text\JsString;
use stdClass;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CloudFailure messages are codes, never output.

/**
 * The cloud client as the settings screens see it (specs/cloud-mode.md §3.3): read from `GET /user/clients`, its
 * transport wrapper removed, then shaped as the local S1 client (specs/admin-api.md S1): pseudo-cid `local`, the
 * modules of the local tree with their defaults, every secret masked (decision D46), `login` and `cors` synthetic,
 * `followers` on, `richContent` off. The unmasked client stays in this object, for this request only: S2, S4, S5
 * and P2 read it here (memoised, §3.1 item 8).
 *
 * Saving (S2, S3) is a read-merge-write (§3.4), since the cloud replaces `config` wholesale: the form is checked with
 * the local rules first, its modules are merged over the cloud's, masked secrets get the cloud's values back, the
 * subtrees the screens do not show (`geolocation`, modules the plugin does not have, the reCAPTCHA Enterprise keys)
 * stay as they are, `login` and `cors` get the values cloud mode needs, and the plugin's `followers`,
 * `richContent` and `profiles` are left out. The plugin's `thread` (decision D146) is the site's own display
 * preference: it is read from and saved in the local settings (AdminSite), never sent to the cloud.
 */
final class CloudSettings
{
    /**
     * The plugin's modules the cloud has no use for, shown with their defaults in cloud mode: `followers` (on) and
     * `profiles` (members' social accounts, off: the profile reads are the cloud's there, decision D145).
     */
    private const LOCAL_ONLY = ['followers', 'profiles'];

    /** Sub-objects of a cloud client that come in the transport wrapper and are not kept. */
    private const DROPPED = ['vapid', 'email', 'turn', 'nostr', 'p2p'];

    /** The modules of the local tree the settings screens edit; S2 merges them over the cloud's. */
    private const EDITED = [
        'moderation',
        'toxicity',
        'translation',
        'language',
        'captcha',
        'authWidget',
        'giphy',
        'entityConfig',
    ];

    /** The plugin's `richContent` in cloud mode: shown read-only and off (§6.5 of the plan's rich-content.md). */
    public const RICH_CONTENT_OFF = [
        'embeds' => [
            'youtube' => false,
            'vimeo' => false,
            'spotify' => false,
            'soundcloud' => false,
            'tiktok' => false,
        ],
        'codeHighlighting' => false,
    ];

    /** Keys of the edited modules the screens never show: the cloud's values stay. */
    private const HIDDEN = ['captcha' => ['credentialsJson', 'projectID']];

    /** @var array{description: string, apiUrl: string, config: array<mixed>, postConfig: array<mixed>}|null */
    private ?array $stored = null;

    /**
     * @param CloudClient $cloud The site's cloud client.
     * @param AdminSite   $site  WordPress's side.
     */
    public function __construct(private CloudClient $cloud, private AdminSite $site)
    {
    }

    /**
     * The site's `cid`.
     */
    public function cid(): string
    {
        return $this->cloud->connection()->cid;
    }

    /**
     * S1's answer: the one client, without its configuration for users who may not change the settings.
     *
     * @throws CloudFailure When the cloud cannot be read.
     */
    public function clients(): AdminAnswer
    {
        $stored = $this->stored();
        $manage = $this->site->canManageSettings();

        return new AdminAnswer(200, ['clients' => [
            $this->client(
                $stored['description'],
                $manage ? self::browserConfig($stored['config'], $this->site->thread()) : null,
                $manage ? $stored['postConfig'] : null,
                new stdClass()
            ) + ['enterpriseModules' => [], 'communityPlugins' => []],
        ]]);
    }

    /**
     * S2: saves the description, `config` and `postConfig` through the read-merge-write, and answers the local S2
     * shape.
     *
     * @param array<string, mixed> $body The request's body.
     * @throws CloudFailure
     */
    public function save(array $body): AdminAnswer
    {
        $description = $body['description'] ?? null;
        if (!is_string($description) || '' === JsString::trim($description)) {
            return AdminAnswer::error(400, 'Valid description is required');
        }
        if (!LocalCid::accepts($body['cid'] ?? null)) {
            return AdminAnswer::error(403, ClientsController::ACCESS_DENIED);
        }
        try {
            $description = $this->site->description($description);
            $config = ClientsController::tree($body, 'config');
            $postConfig = ClientsController::tree($body, 'postConfig');
            if (null !== $config) {
                $config = SiteConfigRules::withoutLegacyKeys($config);
                SiteConfigRules::check($config);
            }
            if (null !== $postConfig) {
                SitePostConfigRules::check($postConfig);
            }
            $saved = $this->write($description, $config ?? [], $postConfig);
            // The site's own display preference stays local (decision D146): saved once the cloud took the rest.
            $thread = $config['thread'] ?? null;
            if (is_array($thread)) {
                $this->site->saveThread($thread);
            }
        } catch (InvalidSettings $invalid) {
            return AdminAnswer::error(400, $invalid->getMessage());
        }

        return new AdminAnswer(200, [
            'success' => true,
            'message' => 'Client updated successfully',
            'client' => $this->client(
                $saved['description'],
                self::browserConfig($saved['config'], $this->site->thread()),
                $saved['postConfig'],
                null
            ),
        ]);
    }

    /**
     * S3: the wizard's rules of the local S3 (admin-api S3 steps 2, 4 and 6) applied to the cloud client, saved as
     * S2 saves; the local S3 shape. The cloud's own quick setup is not called: it would overwrite `config.login` from
     * the wizard and replace `config.language` (specs/cloud-mode.md §10 item 1).
     *
     * @throws CloudFailure
     */
    public function quickSetup(AdminCall $call): AdminAnswer
    {
        if (!LocalCid::accepts($call->param('cid'))) {
            return AdminAnswer::error(403, QuickSetupController::ACCESS_DENIED);
        }
        $body = $call->body ?? [];
        $stored = $this->stored();
        $changed = [];
        try {
            $label = self::firstText($body['description'] ?? null, $body['siteName'] ?? null);
            $description = null === $label ? $stored['description'] : $this->site->description($label);
            $incoming = $body['config'] ?? null;
            $entity = JsValue::isObject($incoming) ? (((array) $incoming)['entityConfig'] ?? null) : null;
            if (JsValue::isObject($entity)) {
                $current = $stored['config']['entityConfig'] ?? null;
                $changed['entityConfig'] = QuickSetupController::placement(
                    ConfigTree::merge(SiteDefaults::MODULES['entityConfig'], is_array($current) ? $current : []),
                    (array) $entity
                );
            }
            $language = $body['language'] ?? null;
            if (is_string($language) && '' !== trim($language)) {
                $module = $stored['config']['language'] ?? null;
                $changed['language'] = ['default' => $this->site->text($language)]
                    + (is_array($module) ? $module : []);
            }
            SiteConfigRules::check($changed);
        } catch (InvalidSettings $invalid) {
            return AdminAnswer::error(400, $invalid->getMessage());
        }
        $saved = $this->write($description, $changed, null);
        $this->site->completeSetup();

        return new AdminAnswer(200, ['success' => true, 'client' => [
            'cid' => AdminCid::LOCAL,
            'description' => $saved['description'],
            'siteUrl' => $this->site->siteUrl(),
            'config' => JsonObjects::of(self::browserConfig($saved['config'], $this->site->thread())),
        ]]);
    }

    /**
     * The read-merge-write of specs/cloud-mode.md §3.4 (steps 2–6). The connect step and the mode switch run it too,
     * with an empty form, to set `login` and `cors` (CloudLoginSetup). A save the cloud accepted changes the widget's
     * configuration version (AdminSite::cloudSettingsSaved()).
     *
     * @param string            $description The description to save.
     * @param array<mixed>      $form        `config` modules from the screens, checked, secrets possibly masked.
     * @param array<mixed>|null $postConfig  `postConfig` sections from the screens, checked; null for none.
     * @return array{description: string, apiUrl: string, config: array<mixed>, postConfig: array<mixed>} The client
     *                                                                                                   as saved.
     * @throws CloudFailure
     * @throws InvalidSettings When a masked key's URL changes (SecretEndpoints::RETYPE); nothing is sent.
     */
    public function write(string $description, array $form, ?array $postConfig): array
    {
        $stored = $this->stored();
        $config = $stored['config'];
        foreach (self::EDITED as $name) {
            if (is_array($form[$name] ?? null)) {
                $module = array_diff_key($form[$name], array_flip(self::HIDDEN[$name] ?? []));
                $current = $config[$name] ?? null;
                $config[$name] = ConfigTree::merge(is_array($current) ? $current : [], $module);
            }
        }
        // Finding S-12: the cloud's stored key goes back only to the URL it was saved with.
        SecretEndpoints::check($config, $stored['config']);
        foreach (SecretFields::in($config) as $path) {
            if (Secret::isMask(ConfigTree::get($config, $path))) {
                $kept = ConfigTree::get($stored['config'], $path);
                $config = is_string($kept) && '' !== $kept ? ConfigTree::with($config, $path, $kept)
                    : ConfigTree::without($config, $path);
            }
        }
        $config['login'] = $this->site->loginUrls() + ['queloraSession' => false]
            + (is_array($config['login'] ?? null) ? $config['login'] : []);
        $config['cors'] = $this->cors(is_array($config['cors'] ?? null) ? $config['cors'] : []);
        // The cloud refuses any module outside its list (`Client.js` "Invalid config keys"): cloud item C5.
        unset($config['followers'], $config['richContent'], $config['thread'], $config['profiles']);
        $postConfig = null === $postConfig
            ? $stored['postConfig']
            : ConfigTree::merge($stored['postConfig'], $postConfig);

        $answer = $this->cloud->dashboard('PUT', '/client/update-cid', [
            'cid' => $this->cid(),
            'description' => $description,
            'config' => JsonObjects::of($config),
            'postConfig' => JsonObjects::of($postConfig),
        ], ['cid' => $this->cid()]);
        $this->site->cloudSettingsSaved();
        $client = $answer->body['client'] ?? null;
        $saved = is_array($client) && $this->cid() === ($client['cid'] ?? null)
            ? $this->decrypted($client)
            : ['description' => $description, 'apiUrl' => '', 'config' => $config, 'postConfig' => $postConfig];
        $saved['apiUrl'] = '' !== $saved['apiUrl'] ? $saved['apiUrl'] : $stored['apiUrl'];

        return $this->stored = $saved;
    }

    /**
     * The site's post defaults as the cloud holds them, over the local defaults: the site layer of a post's effective
     * configuration (P2).
     *
     * @return array<mixed>
     * @throws CloudFailure
     */
    public function postConfig(): array
    {
        return ConfigTree::merge(SitePostConfigStore::DEFAULTS, $this->stored()['postConfig']);
    }

    /**
     * A module the browser sent back (a provider test's form) with each masked secret replaced by the cloud's stored
     * value, `""` when the cloud holds none (specs/cloud-mode.md §3.2 S4, S5).
     *
     * @param string       $name   The module (`moderation`, `toxicity`).
     * @param array<mixed> $module The form's module.
     * @return array<mixed>
     * @throws CloudFailure
     * @throws InvalidSettings When a masked key's URL changes (SecretEndpoints::RETYPE, finding S-12).
     */
    public function revealed(string $name, array $module): array
    {
        $stored = $this->stored()['config'];
        $tree = [$name => $module];
        SecretEndpoints::check($tree, $stored);
        foreach (SecretFields::in($tree) as $path) {
            if (Secret::isMask(ConfigTree::get($tree, $path))) {
                $kept = ConfigTree::get($stored, $path);
                $tree = ConfigTree::with($tree, $path, is_string($kept) ? $kept : '');
            }
        }

        return $tree[$name];
    }

    /**
     * The cloud client, unmasked, read once per request.
     *
     * @return array{description: string, apiUrl: string, config: array<mixed>, postConfig: array<mixed>}
     * @throws CloudFailure When the cloud cannot be read, or does not list this site's client.
     */
    public function stored(): array
    {
        if (null !== $this->stored) {
            return $this->stored;
        }
        $body = $this->cloud->dashboard('GET', '/user/clients', null, ['cid' => $this->cid()])->body;
        $clients = is_array($body['clients'] ?? null) ? $body['clients'] : [];
        foreach ($clients as $client) {
            if (is_array($client) && $this->cid() === ($client['cid'] ?? null)) {
                return $this->stored = $this->decrypted($client);
            }
        }

        // The credential does not cover this site's client.
        throw new CloudFailure(CloudFailure::AUTH, 'client_not_listed', 200);
    }

    /**
     * A cloud client's description, public API URL, `config` and `postConfig`, out of the transport wrapper.
     *
     * @param array<mixed> $client
     * @return array{description: string, apiUrl: string, config: array<mixed>, postConfig: array<mixed>}
     * @throws CloudFailure When a wrapper does not decrypt with the site's `cid`.
     */
    public function decrypted(array $client): array
    {
        return [
            'description' => is_string($client['description'] ?? null) ? $client['description'] : '',
            'apiUrl' => is_string($client['apiUrl'] ?? null) ? $client['apiUrl'] : '',
            'config' => $this->unwrap($client['config'] ?? null),
            'postConfig' => $this->unwrap($client['postConfig'] ?? null),
        ];
    }

    /**
     * The local S1 client of a description and trees; `{}` for each tree given as null (moderators).
     *
     * @param array<mixed>|null $config     The browser view of `config` (browserConfig()), or null.
     * @param array<mixed>|null $postConfig The cloud's `postConfig`, or null.
     * @param stdClass|null     $resilience `{}` in S1, null in S2.
     * @return array<string, mixed>
     */
    public function client(string $description, ?array $config, ?array $postConfig, ?stdClass $resilience): array
    {
        $client = [
            'cid' => AdminCid::LOCAL,
            'description' => $description,
            // The URL the widget uses in cloud mode (development override included); the cloud's own when unknown.
            'apiUrl' => '' !== $this->cloud->connection()->publicApiUrl ? $this->cloud->connection()->publicApiUrl
                : ($this->stored['apiUrl'] ?? ''),
            'siteUrl' => $this->site->siteUrl(),
            'config' => null === $config ? new stdClass() : JsonObjects::of($config),
            'postConfig' => null === $postConfig ? new stdClass()
                : JsonObjects::of(ConfigTree::merge(SitePostConfigStore::DEFAULTS, $postConfig)),
        ];
        foreach (self::DROPPED as $name) {
            $client[$name] = new stdClass();
        }
        $client['resilience'] = $resilience;

        return $client;
    }

    /**
     * What the settings screens may see of a cloud `config` (§3.3 steps 3–5): the modules of the local tree with
     * their defaults; `login` and `cors` the local synthetic values (the widget secret never leaves the server);
     * `followers` on (the cloud has no such switch); `richContent` all off, since the cloud's `/config` decides and
     * sends no embeds yet (plan specs/rich-content.md §6.5); `thread` the site's local module (decision D146: the
     * page sends it as an override in cloud mode, PageConfig); every secret the mask when the cloud holds one, `""`
     * otherwise; the reCAPTCHA Enterprise credentials never shown (D29); no `…Cipher` key.
     *
     * @param array<mixed> $config The cloud's `config`, decrypted.
     * @param array<mixed> $thread The local `thread` module (AdminSite::thread()).
     * @return array<string, mixed>
     */
    public static function browserConfig(array $config, array $thread = SiteDefaults::MODULES['thread']): array
    {
        $tree = [];
        foreach (SiteDefaults::MODULES as $name => $default) {
            $cloud = $config[$name] ?? null;
            $local = in_array($name, SiteDefaults::SYNTHETIC_MODULES, true) || in_array($name, self::LOCAL_ONLY, true);
            $tree[$name] = $local || !is_array($cloud)
                ? $default
                : ConfigTree::merge($default, self::withoutCiphers($cloud));
        }
        $tree['richContent'] = self::RICH_CONTENT_OFF;
        $tree['thread'] = ConfigTree::merge(SiteDefaults::MODULES['thread'], $thread);
        foreach (SecretFields::in($tree) as $path) {
            if (ConfigTree::has($tree, $path)) {
                $value = ConfigTree::get($tree, $path);
                $tree = ConfigTree::with($tree, $path, is_string($value) && '' !== $value ? Secret::MASK : '');
            }
        }
        foreach (SiteDefaults::DISCARDED_KEYS['captcha'] as $key) {
            unset($tree['captcha'][$key]);
        }
        // Never stored by the plugin (reCAPTCHA Enterprise, D29); the form keeps its default.
        $tree['captcha']['credentialsJson'] = '{}';

        return $tree;
    }

    /**
     * A wrapped sub-object as plain arrays; a plain object (a cloud that dropped the wrapper, C5) as it is.
     *
     * @return array<mixed>
     * @throws CloudFailure
     */
    private function unwrap(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || '' === $value) {
            return [];
        }
        try {
            return TransportCipher::unwrap($value, $this->cid());
        } catch (UndecryptableSecret) {
            throw new CloudFailure(CloudFailure::UNAVAILABLE, 'invalid_response', 200);
        }
    }

    /**
     * A module without the `…Cipher` keys a cloud may still hold beside a secret it could not decrypt.
     *
     * @param array<mixed> $module
     * @return array<mixed>
     */
    private static function withoutCiphers(array $module): array
    {
        foreach ($module as $key => $value) {
            if (str_ends_with((string) $key, 'Cipher')) {
                unset($module[$key]);
            } elseif (is_array($value)) {
                $module[$key] = self::withoutCiphers($value);
            }
        }

        return $module;
    }

    /**
     * The cloud's CORS settings with the site's origin allowed (§3.4 item 4, C8).
     *
     * @param array<mixed> $cors
     * @return array<mixed>
     */
    private function cors(array $cors): array
    {
        $origins = is_array($cors['allowedOrigins'] ?? null) ? array_values($cors['allowedOrigins']) : [];
        $origin = self::origin($this->site->siteUrl());
        if (!in_array($origin, $origins, true)) {
            $origins[] = $origin;
        }

        return ['enabled' => true, 'allowedOrigins' => $origins] + $cors;
    }

    /**
     * The origin of a URL, as a browser sends it: scheme, host, and the port when it is not the scheme's default.
     */
    public static function origin(string $url): string
    {
        $parts = wp_parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $default = 'https' === $scheme ? 443 : 80;

        return $scheme . '://' . strtolower((string) ($parts['host'] ?? ''))
            . (null === $port || $default === $port ? '' : ':' . $port);
    }

    /**
     * The first non-empty text of the values, or null.
     */
    private static function firstText(mixed ...$values): ?string
    {
        foreach ($values as $value) {
            if (is_string($value) && '' !== $value) {
                return $value;
            }
        }

        return null;
    }
}
