<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification;

use Closure;
use DateTimeZone;
use Quelora\Comments\Cloud\Export\ExportStorage;
use Quelora\Comments\Cloud\Import\ImportedPackage;
use Quelora\Comments\Domain\Profiles\InterfaceLanguage;
use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\Extension;
use Quelora\Comments\Extensions\ExtensionHooks;
use Quelora\Comments\Extensions\ExtensionJob;
use Quelora\Comments\Extensions\ExtensionSwitch;
use Quelora\Comments\Extensions\PackageImporter;
use Quelora\Comments\Extensions\Gamification\Assets\AssetFolder;
use Quelora\Comments\Extensions\Gamification\Engine\RelevelJob;
use Quelora\Comments\Extensions\Gamification\Package\CloudPackageImport;
use Quelora\Comments\Extensions\Gamification\Engine\SiteCalendar;
use Quelora\Comments\Extensions\Gamification\Engine\TickJob;
use Quelora\Comments\Extensions\Gamification\Cli\GamificationCommand;
use Quelora\Comments\Extensions\Gamification\Events\EventMapper;
use Quelora\Comments\Extensions\Gamification\Packs\PackImportJob;
use Quelora\Comments\Extensions\Gamification\Packs\PackRunStore;
use Quelora\Comments\Extensions\Gamification\Schema\AddEventProfileKey;
use Quelora\Comments\Extensions\Gamification\Schema\AddTranslations;
use Quelora\Comments\Extensions\Gamification\Schema\CreateGamificationTables;
use Quelora\Comments\Infrastructure\Cache\ObjectCache;
use Quelora\Comments\Infrastructure\Cache\WordPressObjectCache;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Settings\OptionStore;
use WP_CLI;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- uninstall drops the extension's own tables.

/**
 * Gamification (decision D92, specs/gamification.md): points, coins, levels and streaks earned from what members do
 * in the comments, as an optional extension that talks to the core only through its extension points (§11.1).
 *
 * While on it registers a listener that records each relevant domain event in its own queue table after the core's
 * commit (one `INSERT IGNORE`, nothing else in the member's request), the `gamification-tick` job that applies the
 * queue every minute when it holds work (points, coins, levels, streaks, quest progress), the `gamification-relevel`
 * job queued when the levels change, the members' routes (`/gamification/me`, `leaderboard`, `user/{author}/public`,
 * `claim`, the shop and inventory, §5), the admin routes (§6.3–§6.12), the shop items' effects (frames, level names
 * and name colors in profile objects, the length bonus, the GIF unlock, §8.4, §9), and what the widget needs (its
 * chunk and `gamification.gifRequiresItem` in `/config`, the frames' `assetBaseUrl`, §8.2). While off it registers
 * nothing and, before its first enable, has no table; its settings routes (`GET`/`PUT /admin/gamification/config`,
 * §6.2) exist on or off, since they turn it on. In cloud mode it stays inert: no public route, no event recorded, no
 * tick, no effect, nothing for the widget, and its admin routes answer the core's refusal of routes without a cloud
 * policy (§10.1). Turning it on creates the tables and writes the defaults (§3.12) where nothing is stored yet.
 *
 * Packs (§6.13, §7) are imported by the `gamification-pack-import` job, from the admin routes or WP-CLI
 * (`wp quelora-comments gamification import`).
 *
 * Members' gamification data is exported and erased with the rest of their personal data (§11.4), in both modes (an
 * erasure also drops the cached leaderboard); the migration package to Quelora Cloud carries its collections and
 * images (§10.2), and the import from it brings them back, whether the extension is on or off (PackageImporter).
 */
final class GamificationExtension implements Extension, PackageImporter
{
    public const ID = 'gamification';

    /** Options the extension owns, removed on uninstall with the data opt-in (§11.3). */
    public const OPTIONS = [
        GamificationConfig::OPTION,
        TickJob::PRUNED_OPTION,
        PackImportJob::PACKS_OPTION,
        PackRunStore::OPTION,
    ];

    /** Rows an erased member may have left behind between the erasure's last page and the anonymization. */
    private const ERASED_LEFTOVERS = 100;

    /** The refusal of GIFs to a member without the unlock while the site requires it (§9.4). */
    public const GIFS_LOCKED = 'GIFs are locked';

    /** @var Closure(string): void */
    private Closure $report;

    /** @var Closure(): DateTimeZone */
    private Closure $timezone;

    /** @var Closure(): ObjectCache */
    private Closure $cache;

    private ?Gamification $services = null;

    /**
     * @param wpdb                       $db          WordPress database access.
     * @param OptionStore                $options     The site's options.
     * @param Clock                      $clock       Stored times.
     * @param ObjectIdGenerator          $ids         Row ids.
     * @param Closure(string): void      $report      Receives a line about a failure (the server's log).
     * @param JobQueue|null              $queue       The core's job queue, for the relevel job; null where no job runs
     *                                                (the uninstaller).
     * @param Transaction|null           $transaction The tick's transactions; null for one of its own.
     * @param (Closure(): DateTimeZone)|null $timezone The site's timezone; null for wp_timezone().
     * @param (Closure(): ObjectCache)|null  $cache    The request's object cache; null for WordPress's.
     * @param GamificationWidget|null        $widget   What the widget needs (§8.2); null where nothing is served.
     * @param AssetFolder|null               $assets   The image folder (§6.12); null for the site's uploads.
     */
    public function __construct(
        private wpdb $db,
        private OptionStore $options,
        private Clock $clock,
        private ObjectIdGenerator $ids,
        Closure $report,
        private ?JobQueue $queue = null,
        private ?Transaction $transaction = null,
        ?Closure $timezone = null,
        ?Closure $cache = null,
        private ?GamificationWidget $widget = null,
        private ?AssetFolder $assets = null
    ) {
        $this->report = $report;
        $this->timezone = $timezone ?? static fn (): DateTimeZone => wp_timezone();
        $this->cache = $cache ?? static fn (): ObjectCache => new WordPressObjectCache();
    }

    public function id(): string
    {
        return self::ID;
    }

    public function migrations(): array
    {
        return [
            new CreateGamificationTables($this->db),
            new AddEventProfileKey($this->db),
            new AddTranslations(
                $this->db,
                new GamificationConfig($this->options),
                static fn (): string => InterfaceLanguage::forLocale(get_locale())
            ),
        ];
    }

    public function install(): void
    {
        $this->services()->defaults()->install();
    }

    public function settingsControllers(ExtensionSwitch $switch): array
    {
        return [$this->services()->configController($switch)];
    }

    public function register(ExtensionHooks $hooks): void
    {
        $services = $this->services();
        $recorder = $services->recorder();
        foreach (EventMapper::TYPES as $type) {
            $hooks->on($type, static function (DomainEvent $event) use ($recorder): void {
                $recorder->record($event);
            });
        }
        // Personal data (§11.4) in both modes: the local tables stay personal data in cloud mode too (D112).
        $hooks->personalData($services->personalData());
        $hooks->on(DomainEvent::PROFILE_ERASED, static function (DomainEvent $event) use ($services): void {
            // The eraser removed the member's rows before it anonymized the profile; a tick that ran in between may
            // have written one more, which goes now that the member can no longer earn.
            if (null !== $event->target) {
                $services->personalData()->erase($event->target->profileId, self::ERASED_LEFTOVERS);
            }
        });
        $hooks->on(DomainEvent::ACCOUNT_DELETED, static function () use ($services): void {
            // The account's rows go with its relations (D107); its profile leaves the leaderboard at once.
            $services->dropLeaderboard();
        });
        $hooks->exportSources(static fn (): array => $services->packageSources());
        $tick = $services->tick();
        $due = static fn (): bool => $tick->due();
        $hooks->job(TickJob::TYPE, $tick, TickJob::MAX_ATTEMPTS, ExtensionJob::EVERY_MINUTE, $due);
        $relevel = $services->relevel();
        if (null !== $relevel) {
            $hooks->job(RelevelJob::TYPE, $relevel);
            $hooks->job(PackImportJob::TYPE, $services->packImportJob(), PackImportJob::MAX_ATTEMPTS);
        }
        // WP-CLI defines its class before it loads WordPress; elsewhere the command does not exist.
        if (class_exists(WP_CLI::class, false) && !$services->inCloudMode()) {
            WP_CLI::add_command(GamificationCommand::NAME, GamificationCommand::forCli($services));
        }
        // Built when the REST API starts; none in cloud mode, where the cloud serves these routes (§10.1).
        $hooks->publicRoutes(
            static fn (): array => $services->inCloudMode()
                ? []
                : [$services->memberReadsController(), $services->claimController(), $services->shopController()]
        );
        // In cloud mode the core refuses them (no cloud policy): the cloud's dashboard manages gamification (D100).
        $hooks->adminRoutes(static fn (): array => $services->adminControllers());
        $widget = $services->widget();
        // `/config` says whether GIFs need the unlock (§9.4, WG4); in cloud mode the cloud's configuration applies.
        $hooks->filterConfig(static function (array $body) use ($services, $widget): array {
            if ($services->inCloudMode()) {
                return $body;
            }
            $body['gamification'] = ['gifRequiresItem' => $services->config()->gifRequiresItem()];

            return null === $widget ? $body : $widget->config($body);
        });
        if (null !== $widget) {
            $hooks->filterPageConfig(
                static fn (array $config, bool $cloud): array => $cloud ? $config : $widget->page($config)
            );
        }
        // The mode and the settings are autoloaded options: deciding what to register costs no query.
        if ($services->inCloudMode()) {
            return;
        }
        $hooks->decorateProfiles($services->cosmetics());
        $effects = $services->memberEffects();
        $hooks->filterCommentLimit(
            static fn (int $limit, int $userId): int => $limit + $effects->lengthBonus($userId)
        );
        if ($services->config()->gifRequiresItem()) {
            $hooks->checkGifs(
                static fn (?int $userId): ?string => null !== $userId && $effects->hasGifUnlock($userId)
                    ? null
                    : self::GIFS_LOCKED
            );
        }
    }

    public function uninstall(): void
    {
        ($this->assets ?? AssetFolder::ofUploads())->removeAll();
        ExportStorage::forPacks()->removeAll();
        $wpdb = $this->db;
        $suppressed = $wpdb->suppress_errors(true);
        foreach ((new GamificationTables($wpdb->prefix))->all() as $table) {
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $table));
        }
        $wpdb->suppress_errors($suppressed);
        foreach (self::OPTIONS as $option) {
            $this->options->delete($option);
        }
    }

    public function packageCollections(): array
    {
        return CloudPackageImport::COLLECTIONS;
    }

    public function importStep(ImportedPackage $package, array $state): ?array
    {
        return $this->services()->packageImport()->step($package, $state);
    }

    /**
     * The extension's services, built once: when the extension is on (or being turned on), or for an import.
     */
    public function services(): Gamification
    {
        if (null === $this->services) {
            $this->services = new Gamification(
                $this->db,
                $this->options,
                $this->clock,
                $this->ids,
                $this->transaction ?? new Transaction($this->db),
                new SiteCalendar(($this->timezone)()),
                $this->report,
                $this->queue,
                $this->cache,
                $this->widget,
                $this->assets
            );
        }

        return $this->services;
    }
}
