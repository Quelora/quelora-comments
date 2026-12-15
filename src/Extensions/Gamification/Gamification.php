<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification;

use Closure;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Export\ExportStorage;
use Quelora\Comments\Domain\Comments\TextCleaner;
use Quelora\Comments\Domain\Profiles\InterfaceLanguage;
use Quelora\Comments\Extensions\ExtensionSwitch;
use Quelora\Comments\Extensions\Gamification\Admin\AdminTables;
use Quelora\Comments\Extensions\Gamification\Admin\ConfigController;
use Quelora\Comments\Extensions\Gamification\Admin\EconomyController;
use Quelora\Comments\Extensions\Gamification\Admin\LevelsController;
use Quelora\Comments\Extensions\Gamification\Admin\MembersController;
use Quelora\Comments\Extensions\Gamification\Admin\PackImportController;
use Quelora\Comments\Extensions\Gamification\Admin\QuestsController;
use Quelora\Comments\Extensions\Gamification\Admin\RulesController;
use Quelora\Comments\Extensions\Gamification\Admin\ShopItemFields;
use Quelora\Comments\Extensions\Gamification\Admin\ShopItemsController;
use Quelora\Comments\Extensions\Gamification\Admin\TranslateController;
use Quelora\Comments\Extensions\Gamification\Admin\UploadController;
use Quelora\Comments\Extensions\Gamification\Api\ActiveEffects;
use Quelora\Comments\Extensions\Gamification\Api\ClaimController;
use Quelora\Comments\Extensions\Gamification\Api\Leaderboard;
use Quelora\Comments\Extensions\Gamification\Api\MemberReadsController;
use Quelora\Comments\Extensions\Gamification\Api\MemberState;
use Quelora\Comments\Extensions\Gamification\Api\ProfileCosmetics;
use Quelora\Comments\Extensions\Gamification\Api\ShopController;
use Quelora\Comments\Extensions\Gamification\Assets\AssetFolder;
use Quelora\Comments\Extensions\Gamification\Claims\Claims;
use Quelora\Comments\Extensions\Gamification\Content\AutoTranslator;
use Quelora\Comments\Extensions\Gamification\Engine\Catalog;
use Quelora\Comments\Extensions\Gamification\Engine\Ledger;
use Quelora\Comments\Extensions\Gamification\Engine\MemberEvents;
use Quelora\Comments\Extensions\Gamification\Engine\Members;
use Quelora\Comments\Extensions\Gamification\Engine\ProfileStore;
use Quelora\Comments\Extensions\Gamification\Engine\RelevelJob;
use Quelora\Comments\Extensions\Gamification\Engine\SiteCalendar;
use Quelora\Comments\Extensions\Gamification\Engine\TickJob;
use Quelora\Comments\Extensions\Gamification\Engine\Totals;
use Quelora\Comments\Extensions\Gamification\Events\EventMapper;
use Quelora\Comments\Extensions\Gamification\Events\EventQueue;
use Quelora\Comments\Extensions\Gamification\Events\EventRecorder;
use Quelora\Comments\Extensions\Gamification\Package\AssetFiles;
use Quelora\Comments\Extensions\Gamification\Package\CloudPackageImport;
use Quelora\Comments\Extensions\Gamification\Package\ConfigDocument;
use Quelora\Comments\Extensions\Gamification\Package\ExportDocuments;
use Quelora\Comments\Extensions\Gamification\Package\TableDocuments;
use Quelora\Comments\Extensions\Gamification\Packs\PackDownload;
use Quelora\Comments\Extensions\Gamification\Packs\PackImport;
use Quelora\Comments\Extensions\Gamification\Packs\PackImportJob;
use Quelora\Comments\Extensions\Gamification\Packs\PackLimits;
use Quelora\Comments\Extensions\Gamification\Packs\PackRunStore;
use Quelora\Comments\Extensions\Gamification\Privacy\GamificationPersonalData;
use Quelora\Comments\Extensions\Gamification\Quests\ProgressStore;
use Quelora\Comments\Extensions\Gamification\Quests\QuestStore;
use Quelora\Comments\Extensions\Gamification\Shop\Inventories;
use Quelora\Comments\Extensions\Gamification\Shop\MemberEffects;
use Quelora\Comments\Extensions\Gamification\Shop\ShopItems;
use Quelora\Comments\Extensions\Gamification\Shop\Store;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Cache\ObjectCache;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Http\Remote\WordPressRemoteHttp;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\Site\TranslationSettings;
use Quelora\Comments\Integrations\Translation\TranslationProviders;
use Throwable;
use wpdb;

/**
 * The gamification engine's object graph for one request (GamificationExtension::services()): the listener, the
 * jobs, the members' and admin routes, the shop and the stores they share. Building it reads nothing.
 */
final class Gamification
{
    private GamificationTables $tables;

    /** @var Closure(): bool */
    private Closure $cloud;

    /** @var Closure(string): void */
    private Closure $report;

    private ?EventQueue $queue = null;

    /** @var Closure(): ObjectCache */
    private Closure $cache;

    private AssetFolder $assets;

    /** @var Closure(): ExportStorage */
    private Closure $packStorage;

    private PackLimits $packLimits;

    private ?PackDownload $download = null;

    private bool $uploadsOnly = true;

    /**
     * @param Closure(string): void     $report Receives a line about a failure.
     * @param JobQueue|null             $jobs   The core's job queue; null where no job runs.
     * @param Closure(): ObjectCache    $cache  The object cache of the request (decision D70).
     * @param GamificationWidget|null   $widget What the widget needs (§8.2); null where no page or route is served.
     * @param AssetFolder|null          $assets The image folder (§6.12); null for the one of the site's uploads.
     */
    public function __construct(
        private wpdb $db,
        private OptionStore $options,
        private Clock $clock,
        private ObjectIdGenerator $ids,
        private Transaction $transaction,
        private SiteCalendar $calendar,
        Closure $report,
        private ?JobQueue $jobs,
        Closure $cache,
        private ?GamificationWidget $widget = null,
        ?AssetFolder $assets = null
    ) {
        $this->cache = $cache;
        $this->assets = $assets ?? AssetFolder::ofUploads();
        $this->packStorage = static fn (): ExportStorage => ExportStorage::forPacks();
        $this->packLimits = new PackLimits();
        $this->tables = new GamificationTables($db->prefix);
        $mode = new CloudMode($options);
        // The mode option is autoloaded and read by the core on every request: checking it costs no query.
        $this->cloud = static fn (): bool => CloudMode::CLOUD === $mode->current();
        $this->report = $report;
    }

    /**
     * The tests' pack import: their own storage and limits, downloads through a double, multipart packs that are not
     * PHP uploads.
     *
     * @param Closure(): ExportStorage $storage
     */
    public function testPacks(Closure $storage, PackLimits $limits, ?PackDownload $download = null): void
    {
        $this->packStorage = $storage;
        $this->packLimits = $limits;
        $this->download = $download;
        $this->uploadsOnly = false;
    }

    /**
     * The listener of the domain events.
     */
    public function recorder(): EventRecorder
    {
        return new EventRecorder(new EventMapper(), $this->queue(), $this->cloud);
    }

    /**
     * The `gamification-tick` job.
     */
    public function tick(): TickJob
    {
        return new TickJob(
            $this->queue(),
            $this->catalog(),
            $this->quests(),
            new MemberEvents(
                $this->transaction,
                $this->queue(),
                $this->ledger(),
                $this->profiles(),
                $this->members(),
                $this->calendar,
                $this->ids,
                $this->progress(),
                $this->totals()
            ),
            $this->calendar,
            $this->clock,
            $this->options,
            $this->cloud,
            $this->report
        );
    }

    /**
     * The controller of `POST /gamification/claim`.
     */
    public function claimController(): ClaimController
    {
        return new ClaimController(
            $this->members(),
            $this->catalog(),
            new Claims(
                $this->transaction,
                $this->profiles(),
                $this->catalog(),
                $this->quests(),
                $this->progress(),
                $this->ledger(),
                $this->totals(),
                $this->calendar,
                $this->ids
            ),
            $this->state(),
            $this->clock,
            $this->report
        );
    }

    /**
     * A member's state (the body of `GET /gamification/me`, a claim's `newState`).
     */
    public function state(): MemberState
    {
        return new MemberState(
            $this->config(),
            $this->profiles(),
            $this->catalog(),
            $this->quests(),
            $this->progress(),
            new ActiveEffects($this->db, $this->tables),
            $this->calendar
        );
    }

    /**
     * The controller of the members' reads: `/gamification/me`, `/leaderboard`, `/user/{author}/public` (§5.2,
     * §5.3, §5.5). Built per request, so its cache memo is the request's.
     */
    public function memberReadsController(): MemberReadsController
    {
        return new MemberReadsController(
            $this->members(),
            $this->state(),
            $this->catalog(),
            $this->profiles(),
            new Leaderboard($this->db, $this->tables, new TableRegistry($this->db->prefix)),
            $this->cacheService(),
            $this->calendar,
            $this->clock,
            $this->report
        );
    }

    /**
     * The controller of the shop and the member's items (§5.6–§5.11).
     */
    public function shopController(): ShopController
    {
        $config = $this->config();

        return new ShopController(
            $this->members(),
            $this->shopItems(),
            $this->inventories(),
            new Store(
                $this->transaction,
                $this->profiles(),
                $this->shopItems(),
                $this->inventories(),
                $this->ledger(),
                $this->ids
            ),
            $this->state(),
            $this->cacheService(),
            $this->clock,
            static fn (): bool => $config->gifRequiresItem(),
            $this->report
        );
    }

    /**
     * The frames, level names and name colors of profile objects (§8.4).
     */
    public function cosmetics(): ProfileCosmetics
    {
        return new ProfileCosmetics($this->db, $this->tables, fn (): CacheService => $this->cacheService());
    }

    /**
     * The members' active items, for the length limit and the GIF unlock (§9.2, §9.4).
     */
    public function memberEffects(): MemberEffects
    {
        return new MemberEffects($this->db, $this->tables, new TableRegistry($this->db->prefix));
    }

    /**
     * The site's gamification settings (read once by each reader: the services outlive a request in the tests).
     */
    public function config(): GamificationConfig
    {
        return new GamificationConfig($this->options);
    }

    /**
     * The image folder of items and level frames (§6.12, §7.5).
     */
    public function assets(): AssetFolder
    {
        return $this->assets;
    }

    /**
     * The settings routes, `GET` and `PUT /admin/gamification/config` (§6.2), which exist whether the extension is on
     * or off. Building them reads nothing.
     */
    public function configController(ExtensionSwitch $switch): ConfigController
    {
        return new ConfigController(
            $switch,
            new GamificationConfig($this->options),
            $this->ids,
            $this->clock,
            $this->cloud,
            fn (): array => $this->defaultNames()['currency']
        );
    }

    /**
     * The admin routes that exist while the extension is on (§6.3–§6.10).
     *
     * @return list<\Quelora\Comments\Infrastructure\Http\Admin\AdminController>
     */
    public function adminControllers(): array
    {
        $tables = new AdminTables($this->db, $this->tables);
        $relevel = $this->relevel();
        $report = $this->report;
        $assets = $this->assets;
        $items = $this->shopItems();

        return [
            new EconomyController($tables, $this->state(), $this->calendar, $this->calendar->zone(), $this->clock),
            new RulesController($tables, $this->ids),
            new LevelsController(
                $tables,
                $this->ids,
                $this->clock,
                static function () use ($relevel, $report): void {
                    try {
                        $relevel?->queue();
                    } catch (Throwable $failure) {
                        // The levels are saved; members move at their next event instead (§4.6).
                        $report(sprintf('Quelora Comments: gamification relevel not queued (%s)', get_class($failure)));
                    }
                },
                static fn (string $path): bool => $assets->exists($path),
                static function (array $paths) use ($assets, $items): void {
                    $assets->delete($items->unreferenced($paths));
                }
            ),
            new QuestsController($tables, $this->ids, $this->clock),
            new MembersController(
                $this->members(),
                $tables,
                $this->state(),
                $this->catalog(),
                $this->profiles(),
                $this->ledger(),
                $this->totals(),
                $this->transaction,
                $this->calendar,
                $this->ids,
                $this->clock
            ),
            new ShopItemsController(
                $items,
                new ShopItemFields(static fn (string $path): bool => $assets->exists($path)),
                $assets,
                $this->ids,
                $this->clock
            ),
            new UploadController($assets, $report),
            new TranslateController(
                $this->autoTranslator(),
                static fn (): string => InterfaceLanguage::forLocale(get_locale())
            ),
            new PackImportController(fn (): PackImport => $this->packImport(), $this->options, $this->uploadsOnly),
        ];
    }

    /**
     * Translations of an administrator's texts by the site's translation provider, when asked (§6.14). The settings
     * are read when it is used.
     */
    public function autoTranslator(): AutoTranslator
    {
        $store = new SiteSettingsStore($this->options, new SecretCipher(new WordPressKeySource()));

        return new AutoTranslator(
            static fn (): TranslationSettings => $store->load()->translation(),
            TranslationProviders::translators(
                new WordPressRemoteHttp(),
                apply_filters(
                    TranslationProviders::TRANSLATION_TIMEOUT_FILTER,
                    TranslationProviders::TRANSLATION_TIMEOUT
                )
            ),
            new TextCleaner(static fn (string $text): string => wp_strip_all_tags($text)),
            $this->report
        );
    }

    /**
     * The pack import's requests (§6.13): uploads, an address, a file of the server.
     */
    public function packImport(): PackImport
    {
        $db = $this->db;

        return new PackImport(
            new PackRunStore($this->options),
            $this->packStorage,
            $this->packLimits,
            $this->jobs,
            static fn (): bool => (new JobRepository($db, new TableRegistry($db->prefix)))
                ->hasOpen(PackImportJob::TYPE),
            static function (string $jobId): void {
                wp_schedule_single_event(time(), JobScheduler::RUN_HOOK, [$jobId]);
            },
            $this->ids,
            $this->clock,
            static fn (): int => (int) wp_max_upload_size()
        );
    }

    /**
     * The `gamification-pack-import` job (§7.3).
     */
    public function packImportJob(): PackImportJob
    {
        $assets = $this->assets;

        return new PackImportJob(
            new PackRunStore($this->options),
            $this->packStorage,
            $this->packLimits,
            $this->jobs,
            $this->shopItems(),
            new ShopItemFields(static fn (string $path): bool => $assets->exists($path)),
            $assets,
            $this->download ?? new PackDownload(),
            $this->options,
            $this->ids,
            $this->clock,
            $this->cloud
        );
    }

    /**
     * A member's gamification data in WordPress's personal data tools (§11.4).
     */
    public function personalData(): GamificationPersonalData
    {
        $calendar = $this->calendar;
        $clock = $this->clock;

        return new GamificationPersonalData(
            $this->db,
            $this->tables,
            static fn (): string => $calendar->month(SqlDateTime::fromMilliseconds($clock->milliseconds())),
            function (): void {
                $this->dropLeaderboard();
            }
        );
    }

    /**
     * Drops every cached leaderboard (§5.3): a member who left (erased, account deleted) must not stay listed.
     */
    public function dropLeaderboard(): void
    {
        $this->cacheService()->bump(MemberReadsController::LEADERBOARD_TAG);
    }

    /**
     * The collections and the images the extension adds to a migration package (specs/gamification.md §10.2), in
     * the order of its table: the settings, profiles, levels, rules, ledger, quests, quest progress, shop items,
     * inventories, then the images. Building them reads the client id and the clock only.
     *
     * @return list<\Quelora\Comments\Cloud\Export\ExportSource|\Quelora\Comments\Cloud\Export\ExportFiles>
     */
    public function packageSources(): array
    {
        $month = $this->calendar->month(SqlDateTime::fromMilliseconds($this->clock->milliseconds()));
        $documents = new ExportDocuments((new ClientId($this->options))->current(), $month);
        $sources = [new ConfigDocument($this->config(), true)];
        foreach (ExportDocuments::TABLES as $collection => $base) {
            $sources[] = new TableDocuments(
                $this->db,
                $this->tables,
                $collection,
                $base,
                static fn (array $row): array => $documents->document($collection, $row)
            );
        }
        $sources[] = new AssetFiles($this->assets, $this->shopItems());

        return $sources;
    }

    /**
     * The import of the extension's part of a migration package from Quelora Cloud (§10.3), on or off.
     */
    public function packageImport(): CloudPackageImport
    {
        return new CloudPackageImport(
            $this->db,
            $this->tables,
            $this->config(),
            $this->assets,
            $this->calendar,
            $this->clock,
            fn (): CacheService => $this->cacheService()
        );
    }

    /**
     * What the widget needs while the extension is on; null where none is served.
     */
    public function widget(): ?GamificationWidget
    {
        return $this->widget;
    }

    /**
     * Whether the site is in cloud mode, where the extension stays inert (§10.1): no route, no event, no tick.
     */
    public function inCloudMode(): bool
    {
        return ($this->cloud)();
    }

    /**
     * The `gamification-relevel` job; null without a job queue.
     */
    public function relevel(): ?RelevelJob
    {
        if (null === $this->jobs) {
            return null;
        }

        return new RelevelJob($this->profiles(), $this->catalog(), $this->jobs, $this->cloud);
    }

    /**
     * The defaults of the first enable, with the currency and level names in the site's language.
     */
    public function defaults(): Defaults
    {
        return new Defaults(
            $this->db,
            $this->tables,
            new GamificationConfig($this->options),
            $this->ids,
            $this->clock,
            fn (): array => $this->defaultNames()
        );
    }

    /**
     * The currency and level names of the first enable, in the site's language, not the administrator's: members
     * see these names.
     *
     * @return array{currency: array{name: string, singularName: string, symbol: string}, levels: list<string>,
     *     language: string}
     */
    public function defaultNames(): array
    {
        $switched = switch_to_locale(get_locale());
        try {
            return [
                'language' => InterfaceLanguage::forLocale(get_locale()),
                'currency' => [
                    'name' => __('Coins', 'quelora-comments'),
                    'singularName' => __('Coin', 'quelora-comments'),
                    'symbol' => '🪙',
                ],
                'levels' => [
                    __('Novice', 'quelora-comments'),
                    __('Seed', 'quelora-comments'),
                    __('Thread Walker', 'quelora-comments'),
                    __('Signal Raiser', 'quelora-comments'),
                    __('Master', 'quelora-comments'),
                    __('Lore Keeper', 'quelora-comments'),
                    __('Oracle', 'quelora-comments'),
                ],
            ];
        } finally {
            if ($switched) {
                restore_previous_locale();
            }
        }
    }

    /**
     * The extension's table names on this site.
     */
    public function tables(): GamificationTables
    {
        return $this->tables;
    }

    private function queue(): EventQueue
    {
        return $this->queue ??= new EventQueue($this->db, $this->tables);
    }

    private function catalog(): Catalog
    {
        return new Catalog($this->db, $this->tables);
    }

    private function profiles(): ProfileStore
    {
        return new ProfileStore($this->db, $this->tables, $this->ids);
    }

    private function ledger(): Ledger
    {
        return new Ledger($this->db, $this->tables);
    }

    private function members(): Members
    {
        return new Members($this->db, new TableRegistry($this->db->prefix));
    }

    private function quests(): QuestStore
    {
        return new QuestStore($this->db, $this->tables);
    }

    private function progress(): ProgressStore
    {
        return new ProgressStore($this->db, $this->tables, $this->ids);
    }

    private function shopItems(): ShopItems
    {
        return new ShopItems($this->db, $this->tables);
    }

    private function inventories(): Inventories
    {
        return new Inventories($this->db, $this->tables);
    }

    /**
     * A cache service on the request's object cache; its memo is the reader's (built per request).
     */
    private function cacheService(): CacheService
    {
        return new CacheService(($this->cache)());
    }

    private function totals(): Totals
    {
        return new Totals($this->ledger(), $this->profiles(), $this->ids);
    }
}
