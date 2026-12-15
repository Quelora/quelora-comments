<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Settings;

use Closure;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\SiteDescription;
use stdClass;

/**
 * The site as the original's one `Client` object (specs/admin-api.md S1, S2): pseudo-cid `local`, description,
 * the read-only URLs, `config` with every secret masked (decision D46) and `postConfig`, both with their defaults.
 * The subtrees the plugin drops (`vapid`, `email`, `turn`, `nostr`, `p2p`, `resilience`) are empty.
 */
final class SiteClient
{
    /** Subtrees of the original client the plugin does not have (§4.6). */
    private const DROPPED = ['vapid', 'email', 'turn', 'nostr', 'p2p'];

    /**
     * @param SiteSettingsStore   $settings    The `config` tree.
     * @param SitePostConfigStore $postConfig  The `postConfig` tree.
     * @param SiteDescription     $description The site's label.
     * @param Closure(): string   $apiUrl      The public API's base URL (`rest_url('quelora/v1')`).
     * @param Closure(): string   $siteUrl     The site's URL (`home_url()`).
     */
    public function __construct(
        private SiteSettingsStore $settings,
        private SitePostConfigStore $postConfig,
        private SiteDescription $description,
        private Closure $apiUrl,
        private Closure $siteUrl
    ) {
    }

    /**
     * The client of S1 for a user who may change the settings.
     *
     * @return array<string, mixed>
     */
    public function forSettings(): array
    {
        return $this->client(
            JsonObjects::of($this->settings->load()->forBrowser()),
            JsonObjects::of($this->postConfig->current()),
            new stdClass()
        ) + ['enterpriseModules' => [], 'communityPlugins' => []];
    }

    /**
     * The client of S1 for a user who may only moderate: no configuration, as the original never showed it to
     * moderators. Pages only need `cid` and `description`.
     *
     * @return array<string, mixed>
     */
    public function forModerators(): array
    {
        return $this->client(new stdClass(), new stdClass(), new stdClass())
            + ['enterpriseModules' => [], 'communityPlugins' => []];
    }

    /**
     * The client of S2's answer: as S1's, without the module lists and with `resilience` null.
     *
     * @return array<string, mixed>
     */
    public function saved(): array
    {
        return $this->client(
            JsonObjects::of($this->settings->load()->forBrowser()),
            JsonObjects::of($this->postConfig->current()),
            null
        );
    }

    /**
     * The client of S3's answer (`PATCH /client/:cid/quick-setup`): the site's label and URL and its `config`.
     *
     * @return array<string, mixed>
     */
    public function afterQuickSetup(): array
    {
        return [
            'cid' => AdminCid::LOCAL,
            'description' => $this->description->current(),
            'siteUrl' => ($this->siteUrl)(),
            'config' => JsonObjects::of($this->settings->load()->forBrowser()),
        ];
    }

    /**
     * @param stdClass      $config     The `config` object.
     * @param stdClass      $postConfig The `postConfig` object.
     * @param stdClass|null $resilience `{}` in S1, null in S2.
     * @return array<string, mixed>
     */
    private function client(stdClass $config, stdClass $postConfig, ?stdClass $resilience): array
    {
        $client = [
            'cid' => AdminCid::LOCAL,
            'description' => $this->description->current(),
            'apiUrl' => ($this->apiUrl)(),
            'siteUrl' => ($this->siteUrl)(),
            'config' => $config,
            'postConfig' => $postConfig,
        ];
        foreach (self::DROPPED as $name) {
            $client[$name] = new stdClass();
        }
        $client['resilience'] = $resilience;

        return $client;
    }
}
