<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud;

use Closure;
use Quelora\Comments\Cloud\Admin\AdminSite;
use Quelora\Comments\Cloud\Admin\CloudLoginSetup;
use Quelora\Comments\Cloud\Availability\CloudAvailability;
use Quelora\Comments\Cloud\Connection\CloudConnectionStore;
use Quelora\Comments\Cloud\Connection\CloudDevOverrides;
use Quelora\Comments\Cloud\Http\CloudClient;
use Quelora\Comments\Cloud\Http\CloudClients;
use Quelora\Comments\Cloud\Http\CloudSigner;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Legal\CloudTerms;
use Quelora\Comments\Cloud\Migration\CloudMigration;
use Quelora\Comments\Cloud\Migration\CommunityFingerprint;
use Quelora\Comments\Cloud\Migration\MigrationExport;
use Quelora\Comments\Cloud\Migration\MigrationStore;
use Quelora\Comments\Cloud\Migration\MigrationUpload;
use Quelora\Comments\Cloud\Seo\CloudThreadSnapshots;
use Quelora\Comments\Cloud\SiteVerification\SiteVerification;
use Quelora\Comments\Cloud\Sync\CloudSyncGate;
use Quelora\Comments\Cloud\Sync\CloudSyncPause;
use Quelora\Comments\Infrastructure\Cache\WordPressTransients;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Database\SystemClock;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * Builds the cloud connection's objects once per request, for the admin routes, the page configuration, the token
 * mint, the sync jobs and the WP-CLI command. Building calls nothing remote and reads nothing until asked.
 */
final class CloudServices
{
    /** The main class of the old `quelora-wp-plugin`, defined while it is active. */
    public const OLD_PLUGIN_CLASS = 'Quelora_Core';

    private ?CloudDevOverrides $dev = null;

    private ?CloudConnectionStore $store = null;

    private ?CloudStatus $status = null;

    private ?CloudClients $clients = null;

    private ?CloudConfigVersion $version = null;

    private ?AdminSite $site = null;

    private ?CloudTerms $terms = null;

    private ?CloudAvailability $availability = null;

    private ?SiteVerification $siteVerification = null;

    /** @var Closure(CloudConfigVersion): AdminSite */
    private Closure $siteFactory;

    /** @var (Closure(): void)|null */
    private ?Closure $backfill;

    /** @var (Closure(): void)|null */
    private ?Closure $reconcile;

    /**
     * @param OptionStore                            $options   The site's options.
     * @param SecretCipher                           $cipher    Encrypts the cloud secrets at rest.
     * @param ClientId                               $clientId  The site's `cid`.
     * @param RemoteHttp                             $http      WordPress's HTTP API.
     * @param Closure(CloudConfigVersion): AdminSite $site      Builds WordPress's side of the settings routes.
     * @param (Closure(): void)|null                 $backfill  Queues the cloud backfill at a switch to cloud mode;
     *                                                          null where no queue exists.
     * @param (Closure(): void)|null                 $reconcile Queues the reconcile of the posts trashed or deleted in
     *                                                          WordPress while in cloud mode, at a switch back to
     *                                                          local mode (D157); null where no queue exists.
     */
    public function __construct(
        private OptionStore $options,
        private SecretCipher $cipher,
        private ClientId $clientId,
        private RemoteHttp $http,
        Closure $site,
        ?Closure $backfill = null,
        ?Closure $reconcile = null
    ) {
        $this->siteFactory = $site;
        $this->backfill = $backfill;
        $this->reconcile = $reconcile;
    }

    /**
     * The site's mode, read on each call.
     */
    public function mode(): CloudMode
    {
        return new CloudMode($this->options);
    }

    /**
     * The development overrides.
     */
    public function dev(): CloudDevOverrides
    {
        return $this->dev ??= new CloudDevOverrides($this->options, static fn (): string => wp_get_environment_type());
    }

    /**
     * The saved connection.
     */
    public function store(): CloudConnectionStore
    {
        return $this->store ??= new CloudConnectionStore($this->options, $this->cipher, $this->dev());
    }

    /**
     * The status option: last call, last test, capabilities.
     */
    public function status(): CloudStatus
    {
        return $this->status ??= new CloudStatus($this->options);
    }

    /**
     * The acceptance of the cloud's Terms of Service and Privacy Policy (decision D149): the condition for sending
     * the cloud any site data.
     */
    public function terms(): CloudTerms
    {
        return $this->terms ??= new CloudTerms($this->options, static fn (): int => time());
    }

    /**
     * Whether Quelora Cloud takes new sites (decision D165): the Quelora team's switch, read when an administrator
     * opens the Cloud tab or connects, kept for hours.
     */
    public function availability(): CloudAvailability
    {
        return $this->availability ??= new CloudAvailability(
            $this->http,
            new WordPressTransients(),
            static fn (): int => time(),
            'Quelora-Comments/' . (defined('QUELORA_COMMENTS_VERSION') ? QUELORA_COMMENTS_VERSION : 'dev')
        );
    }

    /**
     * The site verification tokens (decision D156): pasted by an administrator, or relayed by the cloud. Held in
     * every mode, with or without a connection.
     */
    public function siteVerification(): SiteVerification
    {
        return $this->siteVerification ??= new SiteVerification($this->options, static fn (): int => time());
    }

    /**
     * Builds the client of a connection.
     */
    public function clients(): CloudClients
    {
        return $this->clients ??= new CloudClients(
            $this->http,
            new CloudSigner(static fn (): int => time(), static fn (): string => home_url()),
            $this->status(),
            $this->dev(),
            static fn (): float => microtime(true)
        );
    }

    /**
     * The widget's configuration version in cloud mode.
     */
    public function configVersion(): CloudConfigVersion
    {
        return $this->version ??= new CloudConfigVersion($this->options);
    }

    /**
     * WordPress's side of the settings routes.
     */
    public function site(): AdminSite
    {
        return $this->site ??= ($this->siteFactory)($this->configVersion());
    }

    /**
     * Sets the cloud client's login and CORS values.
     */
    public function loginSetup(): CloudLoginSetup
    {
        return new CloudLoginSetup($this->site());
    }

    /**
     * The client of the saved connection; null when none is saved.
     */
    public function client(): ?CloudClient
    {
        $connection = $this->store()->load($this->clientId->current());

        return null === $connection ? null : $this->clients()->of($connection);
    }

    /**
     * The move to Quelora Cloud and back (stage 5.7): the state machine of the Cloud tab and WP-CLI.
     *
     * @param MigrationExport      $export      The export.
     * @param CommunityFingerprint $fingerprint The digest of the community data.
     * @param (Closure(): bool)|null $importing Whether an import from Quelora Cloud writes the site's data (5.8).
     * @param MigrationUpload|null   $upload    The upload's jobs (decision D158); null where it is not offered.
     */
    public function migration(
        MigrationExport $export,
        CommunityFingerprint $fingerprint,
        ?Closure $importing = null,
        ?MigrationUpload $upload = null
    ): CloudMigration {
        return new CloudMigration(
            $this->mode(),
            $this->options,
            new MigrationStore($this->options),
            $this->modeSwitch(),
            $this->store(),
            $this->clientId,
            $this->status(),
            $this->terms(),
            $export,
            static fn (int $since): string => $fingerprint->of($since),
            fn (): bool => $this->dev()->honoured(),
            // The old cloud-only plugin (widget-integration.md §6.1) defines this class while it is active.
            static fn (): bool => class_exists(self::OLD_PLUGIN_CLASS, false),
            ObjectIdGenerator::fromSystem(),
            new SystemClock(),
            $importing,
            $upload
        );
    }

    /**
     * The mode switch the migration drives (specs/cloud-mode.md §6.5 step 3).
     */
    public function modeSwitch(): CloudModeSwitch
    {
        return new CloudModeSwitch(
            $this->options,
            $this->store(),
            $this->clients(),
            $this->clientId,
            $this->loginSetup(),
            $this->configVersion(),
            $this->status(),
            $this->terms(),
            fn (): bool => $this->dev()->honoured(),
            $this->backfill,
            $this->reconcile
        );
    }

    /**
     * The pause of the cloud sync jobs.
     */
    public function syncPause(): CloudSyncPause
    {
        return new CloudSyncPause($this->options, static fn (): int => time());
    }

    /**
     * What every cloud sync job does around its calls: cloud mode only, the accepted terms, the pause, the retries.
     */
    public function syncGate(): CloudSyncGate
    {
        return new CloudSyncGate(
            $this->mode(),
            fn (): ?CloudClient => $this->client(),
            $this->syncPause(),
            $this->terms()
        );
    }

    /**
     * The SEO snapshots of the cloud's public threads.
     */
    public function seoSnapshots(): CloudThreadSnapshots
    {
        return new CloudThreadSnapshots(new WordPressTransients(), $this->options);
    }

    /**
     * What the page configuration reads in cloud mode.
     *
     * @param string $pluginVersion The plugin version.
     */
    public function widget(string $pluginVersion): CloudWidget
    {
        return new CloudWidget($this->mode(), $this->store(), $this->configVersion(), $pluginVersion, $this->status());
    }
}
