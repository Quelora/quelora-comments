<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments;

use Quelora\Comments\Admin\AdminMenu;
use Quelora\Comments\Admin\Notices\UpdateMessage;
use Quelora\Comments\Admin\Notices\UserNotices;
use Quelora\Comments\Admin\Notices\WhatsNew;
use Quelora\Comments\Admin\App\AdminAssets;
use Quelora\Comments\Admin\App\AdminBootstrap;
use Quelora\Comments\Admin\App\BuildAsset;
use Quelora\Comments\Admin\Editor\PostEditor;
use Quelora\Comments\Admin\Posts\CommentsColumn;
use Quelora\Comments\Admin\App\AdminPage;
use Quelora\Comments\Admin\MigrationErrorNotice;
use Quelora\Comments\Admin\NativeImportAction;
use Quelora\Comments\Admin\StatusPage;
use Quelora\Comments\Admin\Status\ClosedComments;
use Quelora\Comments\Admin\Status\SecretAudit;
use Quelora\Comments\Admin\Status\CloudSummary;
use Quelora\Comments\Admin\Status\StatusCollector;
use Quelora\Comments\Admin\Status\StatusView;
use Quelora\Comments\Admin\Usage\TopReaders;
use Quelora\Comments\Admin\Usage\UsageServices;
use Quelora\Comments\Admin\Usage\UsageSiteHealth;
use Quelora\Comments\Admin\Usage\UsageSummary;
use Quelora\Comments\Api\Admin\Cloud\WordPressAdminSite;
use Quelora\Comments\Api\Admin\CloudRoutes;
use Quelora\Comments\Api\Admin\JobRoutes;
use Quelora\Comments\Api\Admin\ModerationRoutes;
use Quelora\Comments\Api\Admin\StatsRoutes;
use Quelora\Comments\Api\Admin\Import\NativeImportController;
use Quelora\Comments\Api\Admin\Notices\NoticesController;
use Quelora\Comments\Api\Admin\Email\EmailSettingsController;
use Quelora\Comments\Api\Admin\Push\PushController;
use Quelora\Comments\Api\Admin\Site\AccessController;
use Quelora\Comments\Api\Admin\Site\SiteVerificationController;
use Quelora\Comments\Api\Admin\Site\UninstallController;
use Quelora\Comments\Api\Admin\Posts\PostEditRights;
use Quelora\Comments\Api\Admin\Posts\PostFormController;
use Quelora\Comments\Api\Admin\Posts\PostListController;
use Quelora\Comments\Api\Admin\Posts\PostTrashController;
use Quelora\Comments\Api\Admin\Settings\AiModerationController;
use Quelora\Comments\Api\Admin\Settings\ClientsController;
use Quelora\Comments\Api\Admin\Settings\ProviderTestsController;
use Quelora\Comments\Api\Admin\Settings\QuickSetupController;
use Quelora\Comments\Api\Admin\Settings\SiteClient;
use Quelora\Comments\Api\Admin\Usage\UsageController;
use Quelora\Comments\Api\Public\Posts\CommentPresenter;
use Quelora\Comments\Api\Public\Posts\ThreadPages;
use Quelora\Comments\Api\Public\PublicRoutes;
use Quelora\Comments\Api\Public\WidgetConfig;
use Quelora\Comments\Blocks\SiteBlocks;
use Quelora\Comments\Cloud\Admin\AdminSite;
use Quelora\Comments\Cloud\Cli\CloudImportCommand;
use Quelora\Comments\Cloud\Cli\ModeCommand;
use Quelora\Comments\Cloud\CloudConfigVersion;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\LocalApiGate;
use Quelora\Comments\Cloud\Migration\CloudExportPort;
use Quelora\Comments\Cloud\Migration\CloudMigration;
use Quelora\Comments\Cloud\Migration\MigrationStore;
use Quelora\Comments\Cloud\Migration\MigrationUpload;
use Quelora\Comments\Cloud\Migration\PackageUploader;
use Quelora\Comments\Cloud\Migration\PackageUploadJob;
use Quelora\Comments\Cloud\Migration\QueuedUpload;
use Quelora\Comments\Cloud\CloudServices;
use Quelora\Comments\Cloud\CloudTokenKey;
use Quelora\Comments\Cloud\Export\CloudExport;
use Quelora\Comments\Cloud\Export\ExportDownload;
use Quelora\Comments\Cloud\Export\ExportJob;
use Quelora\Comments\Cloud\Import\CloudFetch;
use Quelora\Comments\Cloud\Import\CloudFetchJob;
use Quelora\Comments\Cloud\Import\CloudImport;
use Quelora\Comments\Cloud\Import\CounterRecount;
use Quelora\Comments\Cloud\Import\ImportingUsers;
use Quelora\Comments\Cloud\Import\ImportJob;
use Quelora\Comments\Cloud\Import\ImportServices;
use Quelora\Comments\Cloud\Import\ImportSteps;
use Quelora\Comments\Cloud\Export\ExportServices;
use Quelora\Comments\Cloud\Http\CloudClient;
use Quelora\Comments\Cloud\ModeTokenKey;
use Quelora\Comments\Cloud\Privacy\CloudPrivacyTools;
use Quelora\Comments\Cloud\SiteVerification\SiteVerification;
use Quelora\Comments\Cloud\Seo\CloudCommentCounts;
use Quelora\Comments\Cloud\Seo\CloudRecentComments;
use Quelora\Comments\Cloud\Seo\CloudSeoRefreshJob;
use Quelora\Comments\Cloud\Sync\CloudBackfillJob;
use Quelora\Comments\Cloud\Sync\CloudPostItems;
use Quelora\Comments\Cloud\Sync\CloudPostStatusJob;
use Quelora\Comments\Cloud\Sync\CloudPostVisibility;
use Quelora\Comments\Cloud\Sync\CloudPostUpsertJob;
use Quelora\Comments\Cloud\Sync\CloudProfileEraseJob;
use Quelora\Comments\Cloud\Sync\CloudProfiles;
use Quelora\Comments\Cloud\Sync\CloudProfileSync;
use Quelora\Comments\Cloud\Sync\CloudProfileUpsertJob;
use Quelora\Comments\Cloud\Sync\CloudSyncHooks;
use Quelora\Comments\Cloud\Sync\CloudSyncJobs;
use Quelora\Comments\Cloud\Sync\CloudSyncStatus;
use Quelora\Comments\Cloud\Sync\SiteUserIds;
use Quelora\Comments\Domain\Comments\Audio\CommentAudios;
use Quelora\Comments\Domain\Comments\TextCleaner;
use Quelora\Comments\Domain\Follows\FollowingSwitch;
use Quelora\Comments\Domain\Identity\ActiveAccounts;
use Quelora\Comments\Domain\Identity\ApiIssuer;
use Quelora\Comments\Domain\Identity\JwtSecretStore;
use Quelora\Comments\Domain\Identity\RequestAuthenticator;
use Quelora\Comments\Domain\Identity\TokenIssuer;
use Quelora\Comments\Domain\Identity\TokenMintEndpoint;
use Quelora\Comments\Domain\Identity\TokenVerifier;
use Quelora\Comments\Domain\Identity\WordPressAuthUrls;
use Quelora\Comments\Domain\Identity\LocalTokenKey;
use Quelora\Comments\Domain\Moderation\Llm\LlmProviders;
use Quelora\Comments\Domain\Moderation\TokenUsage;
use Quelora\Comments\Domain\Moderation\Toxicity\ToxicityProviders;
use Quelora\Comments\Domain\Notifications\Email\EmailBranding;
use Quelora\Comments\Domain\Notifications\Email\EmailMessages;
use Quelora\Comments\Domain\Notifications\Email\NotificationEmailComposer;
use Quelora\Comments\Domain\Notifications\Email\NotificationEmailJob;
use Quelora\Comments\Domain\Notifications\Email\NotificationTemplate;
use Quelora\Comments\Domain\Notifications\Email\UnsubscribeLinks;
use Quelora\Comments\Domain\Notifications\Email\WordPressMail;
use Quelora\Comments\Domain\Notifications\Push\PushDelivery;
use Quelora\Comments\Domain\Notifications\Push\PushNotificationJob;
use Quelora\Comments\Domain\Posts\CommentCounts;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Domain\Posts\EntityLookup;
use Quelora\Comments\Domain\Posts\PostBackfill;
use Quelora\Comments\Domain\Posts\PostBackfillJob;
use Quelora\Comments\Domain\Posts\PostHooks;
use Quelora\Comments\Domain\Posts\PostReconcileJob;
use Quelora\Comments\Domain\Posts\PostReconciler;
use Quelora\Comments\Domain\Posts\PostProvisioner;
use Quelora\Comments\Domain\Posts\PostSync;
use Quelora\Comments\Domain\Posts\PublishedPostIds;
use Quelora\Comments\Domain\Posts\WordPressPosts;
use Quelora\Comments\Domain\Privacy\CommentErasure;
use Quelora\Comments\Domain\Privacy\MemberErasure;
use Quelora\Comments\Domain\Privacy\ProfileAnonymizer;
use Quelora\Comments\Domain\Privacy\RelationErasure;
use Quelora\Comments\Domain\Profiles\ImageStore;
use Quelora\Comments\Domain\Profiles\InterfaceLanguage;
use Quelora\Comments\Domain\Profiles\PicturePolicy;
use Quelora\Comments\Domain\Profiles\ProfileEraser;
use Quelora\Comments\Domain\Profiles\ProfileHooks;
use Quelora\Comments\Domain\Profiles\ProfileProvisioner;
use Quelora\Comments\Domain\Profiles\ProfileRelationsEraseJob;
use Quelora\Comments\Domain\Profiles\ProfileSync;
use Quelora\Comments\Domain\Profiles\Social\SocialAccountStore;
use Quelora\Comments\Domain\Profiles\UniqueNameGenerator;
use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Domain\Profiles\UserIdentity;
use Quelora\Comments\Domain\Profiles\WordPressUsers;
use Quelora\Comments\Extensions\Events\DomainEvents;
use Quelora\Comments\Extensions\ExtensionErasure;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Extensions\ExtensionRegistry;
use Quelora\Comments\Extensions\Gamification\GamificationExtension;
use Quelora\Comments\Extensions\Gamification\GamificationWidget;
use Quelora\Comments\Frontend\ActivePage;
use Quelora\Comments\Frontend\CommentsNumber;
use Quelora\Comments\Frontend\AnchorPlacement;
use Quelora\Comments\Frontend\EmailUnsubscribe;
use Quelora\Comments\Frontend\Frontend;
use Quelora\Comments\Frontend\LoginHint;
use Quelora\Comments\Frontend\PageConfig;
use Quelora\Comments\Frontend\RecentComments;
use Quelora\Comments\Frontend\SiteVerificationProof;
use Quelora\Comments\Frontend\WidgetAssets;
use Quelora\Comments\Frontend\WidgetLoader;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Cache\ObjectCache;
use Quelora\Comments\Infrastructure\Cache\WordPressObjectCache;
use Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable;
use Quelora\Comments\Infrastructure\Crypto\InvalidEncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\HookGuard;
use Quelora\Comments\Infrastructure\Database\MigrationFailed;
use Quelora\Comments\Infrastructure\Database\MigrationRunner;
use Quelora\Comments\Infrastructure\Database\Migrations;
use Quelora\Comments\Infrastructure\Database\Lock;
use Quelora\Comments\Infrastructure\Database\OptionLock;
use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Audio\AudioRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Blocks\BlockRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Bookmarks\BookmarkRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\ThreadQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\TranslationRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Counters;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Imports\CommentImportRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostCommentCounts;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Privacy\PersonalDataQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\Repository\RateEventRepository;
use Quelora\Comments\Infrastructure\Database\Repository\ReadCountRepository;
use Quelora\Comments\Infrastructure\Database\Repository\RecentWrites;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Stats\BlockListsQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Shares\ShareRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Push\PushSubscriptionRepository;
use Quelora\Comments\Infrastructure\Database\SystemClock;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Database\Uninstaller;
use Quelora\Comments\Infrastructure\Http\Admin\AdminAccess;
use Quelora\Comments\Infrastructure\Http\Admin\AdminApi;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRouteRegistrar;
use Quelora\Comments\Infrastructure\Http\Captcha\CaptchaCheck;
use Quelora\Comments\Infrastructure\Http\ClientHeader;
use Quelora\Comments\Infrastructure\Http\Access\AccessSettings;
use Quelora\Comments\Infrastructure\Http\Access\BlockList;
use Quelora\Comments\Infrastructure\Http\Access\CorsPolicy;
use Quelora\Comments\Infrastructure\Http\ClientIp;
use Quelora\Comments\Infrastructure\Http\HttpCaching;
use Quelora\Comments\Infrastructure\Http\PublicApi;
use Quelora\Comments\Infrastructure\Http\RateLimit\ApcuCounters;
use Quelora\Comments\Infrastructure\Http\RateLimit\EventRateLimiter;
use Quelora\Comments\Infrastructure\Http\RateLimit\IpRateLimiter;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateEventPrune;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateLimiting;
use Quelora\Comments\Infrastructure\Http\RateLimit\ReadLimiter;
use Quelora\Comments\Infrastructure\Http\RateLimit\WriteRateLimiter;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;
use Quelora\Comments\Infrastructure\Http\Remote\WordPressRemoteHttp;
use Quelora\Comments\Infrastructure\Http\RequestPipeline;
use Quelora\Comments\Infrastructure\Http\Route;
use Quelora\Comments\Infrastructure\Http\RouteRegistrar;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Jobs\ActivityPurgeJob;
use Quelora\Comments\Infrastructure\Jobs\JobLogQuery;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Jobs\JobRunner;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Jobs\JobSwitches;
use Quelora\Comments\Infrastructure\Logging\ServerLog;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionPrimer;
use Quelora\Comments\Infrastructure\Settings\SetupState;
use Quelora\Comments\Infrastructure\Settings\OptionStore;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\SiteDescription;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Infrastructure\Usage\ExternalSpend;
use Quelora\Comments\Infrastructure\Usage\MeteredRemoteHttp;
use Quelora\Comments\Infrastructure\Usage\UsageHooks;
use Quelora\Comments\Infrastructure\Usage\UsageHourly;
use Quelora\Comments\Integrations\WebPush\PayloadCipher;
use Quelora\Comments\Integrations\WebPush\PushEndpoint;
use Quelora\Comments\Integrations\WebPush\PushKeys;
use Quelora\Comments\Integrations\WebPush\PushTransport;
use Quelora\Comments\Integrations\AiClient\WordPressAiClient;
use Quelora\Comments\Integrations\Captcha\CaptchaHosts;
use Quelora\Comments\Integrations\Captcha\CaptchaProviders;
use Quelora\Comments\Integrations\Captcha\RecaptchaVerifier;
use Quelora\Comments\Integrations\Captcha\SiteCaptcha;
use Quelora\Comments\Integrations\NativeComments\CommentAuthors;
use Quelora\Comments\Integrations\NativeComments\GuestProfile;
use Quelora\Comments\Integrations\NativeComments\ImportCommand;
use Quelora\Comments\Integrations\NativeComments\NativeCommentImporter;
use Quelora\Comments\Integrations\NativeComments\NativeComments;
use Quelora\Comments\Integrations\NativeComments\NativeImport;
use Quelora\Comments\Integrations\NativeComments\NativeImportJob;
use Quelora\Comments\Integrations\NativeComments\NativeText;
use Quelora\Comments\Integrations\Privacy\ExportItems;
use Quelora\Comments\Integrations\Privacy\MemberLookup;
use Quelora\Comments\Integrations\Privacy\PersonalDataEraser;
use Quelora\Comments\Integrations\Privacy\PersonalDataExporter;
use Quelora\Comments\Integrations\Privacy\PrivacyTools;
use WP_CLI;
use WP_REST_Request;
use WP_REST_Response;
use wpdb;

/**
 * Composition root: builds the service graph and registers WordPress hooks. Holds no business logic.
 */
final class Plugin
{
    /**
     * Seconds after which a migration lock left by a crashed request is taken over.
     */
    private const MIGRATION_LOCK_TTL = 600;

    /**
     * Seconds `plugins_loaded` waits before retrying a failed migration, so a broken one does not run on every request.
     */
    private const MIGRATION_RETRY_DELAY = 300;

    /**
     * @param string               $pluginFile Absolute path of quelora-comments.php.
     * @param MigrationRunner      $migrations Schema migrations.
     * @param OptionStore          $options    The site's options.
     * @param MigrationErrorNotice $notice     Admin notice for failed migrations.
     * @param \Closure(): int       $clock      Returns the current Unix time.
     * @param ProfileHooks|null    $profiles   Account callbacks; null where only the lifecycle is under test.
     * @param PostHooks|null       $posts      Post callbacks; null where only the lifecycle is under test.
     * @param JwtSecretStore|null  $jwtSecret  Token signing secret, created on activation; null in lifecycle tests.
     * @param TokenMintEndpoint|null $tokens   The token mint endpoint; null where only the lifecycle is under test.
     * @param JobScheduler|null    $jobs       The job queue's cron events; null where only the lifecycle is under test.
     * @param PublicApi|null       $api        The public REST API; null where only the lifecycle is under test.
     * @param PostBackfill|null    $backfill   Queues the posts backfill; null where only the lifecycle is under test.
     * @param ClientId|null        $clientId   The site's client id, created on activation; null in lifecycle tests.
     * @param AdminMenu|null       $menu       The wp-admin menu and its pages; null where only the lifecycle is under
     *                                         test.
     * @param Frontend|null        $frontend   The front-end injection; null where only the lifecycle is under test.
     * @param AdminApi|null        $adminApi   The admin REST API; null where only the lifecycle is under test.
     * @param PostEditor|null      $editor     A post's comment settings in the post editors; null where only the
     *                                         lifecycle is under test.
     * @param NativeImport|null    $import     The import of native comments (status screen button, WP-CLI); null
     *                                         where only the lifecycle is under test.
     * @param PrivacyTools|null    $privacy    The personal data exporters and eraser and the privacy policy text;
     *                                         null where only the lifecycle is under test.
     * @param RateEventPrune|null  $rateEvents The hourly prune of the rate events table; null where only the
     *                                         lifecycle is under test.
     * @param CloudServices|null   $cloud      The cloud connection (the `wp quelora-comments mode` command); null
     *                                         where only the lifecycle is under test.
     * @param CloudSyncHooks|null  $cloudSync  The hooks of cloud mode, registered in cloud mode only; null where only
     *                                         the lifecycle is under test.
     * @param ExtensionRegistry|null $extensions The extensions, booted on `plugins_loaded`; null where only the
     *                                         lifecycle is under test.
     * @param CloudPrivacyTools|null $cloudPrivacy The personal data tools of cloud mode, registered in cloud mode
     *                                         only; null where only the lifecycle is under test.
     * @param (\Closure(): CloudExport)|null $export The export to Quelora Cloud (its download and expiry); null where
     *                                         only the lifecycle is under test.
     * @param (\Closure(): CloudImport)|null $cloudImport The import from Quelora Cloud (its WP-CLI command); null
     *                                         where only the lifecycle is under test.
     * @param CommentCounts|null   $commentCounts The Quelora comment counts of the request's posts (task 3.15); null
     *                                         where only the lifecycle is under test.
     * @param CommentsNumber|null  $commentsNumber The count themes show (`get_comments_number`); null where only the
     *                                         lifecycle is under test.
     * @param CommentsColumn|null  $commentsColumn The posts lists' "Comments" column; null where only the lifecycle is
     *                                         under test.
     * @param UsageHooks|null      $usage      The usage measures (stage 10); null where only the lifecycle is under
     *                                         test.
     * @param UsageSiteHealth|null $siteHealth The Site Health checks of the usage (stage 10); null where only the
     *                                         lifecycle is under test.
     * @param MigrationUpload|null $upload     The upload of the migration's package (the `mode upload` command);
     *                                         null where only the lifecycle is under test.
     * @param (\Closure(): CloudFetch)|null $cloudFetch The download of Quelora Cloud's package (the `cloud-import
     *                                         fetch` command); null where only the lifecycle is under test.
     */
    public function __construct(
        private string $pluginFile,
        private MigrationRunner $migrations,
        private OptionStore $options,
        private MigrationErrorNotice $notice,
        private \Closure $clock,
        private ?ProfileHooks $profiles = null,
        private ?PostHooks $posts = null,
        private ?JwtSecretStore $jwtSecret = null,
        private ?TokenMintEndpoint $tokens = null,
        private ?JobScheduler $jobs = null,
        private ?PublicApi $api = null,
        private ?PostBackfill $backfill = null,
        private ?ClientId $clientId = null,
        private ?AdminMenu $menu = null,
        private ?Frontend $frontend = null,
        private ?AdminApi $adminApi = null,
        private ?PostEditor $editor = null,
        private ?NativeImport $import = null,
        private ?PrivacyTools $privacy = null,
        private ?RateEventPrune $rateEvents = null,
        private ?CloudServices $cloud = null,
        private ?CloudSyncHooks $cloudSync = null,
        private ?ExtensionRegistry $extensions = null,
        private ?CloudPrivacyTools $cloudPrivacy = null,
        private ?\Closure $export = null,
        private ?\Closure $cloudImport = null,
        private ?CommentCounts $commentCounts = null,
        private ?CommentsNumber $commentsNumber = null,
        private ?CommentsColumn $commentsColumn = null,
        private ?UsageHooks $usage = null,
        private ?UsageSiteHealth $siteHealth = null,
        private ?MigrationUpload $upload = null,
        private ?\Closure $cloudFetch = null
    ) {
    }

    /**
     * Builds the plugin with its production dependencies.
     *
     * @param string $pluginFile Absolute path of quelora-comments.php.
     * @param wpdb   $db         WordPress database access.
     */
    public static function create(string $pluginFile, wpdb $db): self
    {
        $options = new WordPressOptionStore();
        $clock = static fn (): int => time();
        $lock = new OptionLock($db, OptionNames::MIGRATION_LOCK, self::MIGRATION_LOCK_TTL, $clock);
        $tables = new TableRegistry($db->prefix);
        $storeClock = new SystemClock();
        // One generator per process: the random part of an ObjectId is fixed per process (specs/identifiers.md).
        $ids = ObjectIdGenerator::fromSystem();
        $guard = new HookGuard(
            // The server's error log: the messages carry no personal data.
            ServerLog::writer(),
            // ms_is_switched() exists only on multisite, the only place sites can be switched.
            static fn (): bool => is_multisite() && ms_is_switched()
        );

        $keys = new WordPressKeySource();
        $cipher = new SecretCipher($keys);
        $jwtSecret = new JwtSecretStore($options, $cipher);
        $issuer = new ApiIssuer();

        $posts = new PostRepository($db, $tables, new Counters($db, $tables), $storeClock);
        $types = EnabledPostTypes::ofSite($options);
        $wordPressPosts = new WordPressPosts();
        $entityLookup = new EntityLookup($db);
        $provisioner = new PostProvisioner($posts, $wordPressPosts, $entityLookup, $types, $ids, $storeClock);
        $postSync = new PostSync($posts, $provisioner);

        $jobRows = new JobRepository($db, $tables);
        $clientId = new ClientId($options);
        $registry = new JobRegistry();
        // The extensions that are on register their points here on `plugins_loaded` (bootExtensions()); the services
        // built below read it later, in hooks and routes (specs/gamification.md §11.1).
        $points = new ExtensionPoints(ServerLog::writer(), $registry);
        $queue = new JobQueue($jobRows, $registry, $ids, $storeClock);
        $extensions = self::extensions($db, $options, $points, $queue, $ids, $pluginFile);
        $cloud = self::cloudServices($options, $cipher, $clientId, $queue);
        $profileSync = new CloudProfileSync($cloud->mode(), $clientId, $queue, $clock);
        $published = new PublishedPostIds($db);
        self::registerCloudJobs($registry, $cloud, $db, $queue, $profileSync, $published, $wordPressPosts, $types);
        $registry->register(
            ActivityPurgeJob::TYPE,
            new ActivityPurgeJob(new ActivityRepository($db, $tables, $storeClock), $storeClock)
        );
        $registry->register(
            PostBackfillJob::TYPE,
            new PostBackfillJob($published, $wordPressPosts, $posts, $provisioner, $types, $queue)
        );
        // Queued by the switch back from cloud mode (decision D157, cloud-mode.md §6.5).
        $registry->register(
            PostReconcileJob::TYPE,
            new PostReconcileJob(new PostReconciler($db, $posts, $postSync), $queue)
        );
        $registry->register(
            NotificationEmailJob::TYPE,
            self::notificationEmailJob($db, $tables, $storeClock),
            NotificationEmailJob::MAX_ATTEMPTS
        );
        $registry->register(
            PushNotificationJob::TYPE,
            self::pushNotificationJob($db, $tables, $storeClock, $queue)
        );
        $importer = self::nativeImporter($db, $tables, $storeClock, $ids, $provisioner, $types, new Transaction($db));
        $registry->register(NativeImportJob::TYPE, new NativeImportJob($importer, $queue));
        $relationsJob = self::profileRelationsEraseJob(
            $db,
            $tables,
            $storeClock,
            $queue,
            new Transaction($db),
            new WordPressObjectCache(),
            ProfileRelationsEraseJob::BATCH,
            $points
        );
        $registry->register(ProfileRelationsEraseJob::TYPE, $relationsJob);
        // Cloud mode freezes the local community tables (decision D96): their maintenance and the import of native
        // comments wait, and so do the e-mails and Web Push queued before the switch, which the cloud sends now (D106,
        // D141; cloud-mode.md §6.4).
        $registry->pauseWhile(
            static fn (): bool => CloudMode::CLOUD === $cloud->mode()->current(),
            [
                ActivityPurgeJob::TYPE,
                ProfileRelationsEraseJob::TYPE,
                NotificationEmailJob::TYPE,
                PushNotificationJob::TYPE,
                NativeImportJob::TYPE,
                PostReconcileJob::TYPE,
            ]
        );
        // While the site moves to the cloud (stage 5.7), the maintenance that would change the exported data without
        // a member's action waits too, so it does not make the package outdated (cloud-mode.md §6.5).
        $registry->pauseWhile(
            static fn (): bool => CloudMode::MIGRATING === $cloud->mode()->current(),
            [ActivityPurgeJob::TYPE, NativeImportJob::TYPE]
        );
        $syncStatus = new CloudSyncStatus($cloud->mode(), $jobRows, $cloud->syncPause());
        $switches = new JobSwitches($options);
        $scheduler = new JobScheduler(
            new JobRunner($jobRows, $registry, $storeClock),
            $queue,
            $guard,
            $switches,
            $points
        );
        // The export to Quelora Cloud (stage 5.6): built on first use, so a page view builds and reads nothing for it.
        $export = ExportServices::lazy(
            $db,
            $tables,
            $options,
            $cipher,
            $clientId,
            $cloud->mode(),
            $queue,
            $scheduler,
            $jobRows,
            $ids,
            $storeClock,
            $points,
            $extensions,
            self::version()
        );
        $registry->register(ExportJob::TYPE, new ExportJob($export));
        // The import from Quelora Cloud (stage 5.8), the way back from cloud mode: runs in every mode.
        $importingUsers = new ImportingUsers();
        $cloudImport = ImportServices::lazy(
            $db,
            $tables,
            $options,
            $cipher,
            $clientId,
            $cloud,
            $export,
            $queue,
            $scheduler,
            $jobRows,
            $ids,
            $storeClock,
            $importingUsers,
            ImportSteps::BATCH,
            $extensions
        );
        $registry->register(ImportJob::TYPE, new ImportJob($cloudImport));
        // The way back without a file (decision D158): the site downloads the package Quelora Cloud makes for it.
        $cloudFetch = ImportServices::fetch($cloud, $options, $cloudImport, $queue, $scheduler, $jobRows, $storeClock);
        $registry->register(
            CloudFetchJob::TYPE,
            new CloudFetchJob($cloudFetch, $queue),
            CloudFetchJob::MAX_ATTEMPTS
        );
        // The way up (decision D158): the migration's package goes to Quelora Cloud from the queue.
        $uploadJobs = new QueuedUpload($queue, $scheduler, $jobRows, new JobLogQuery($db, $tables));
        $registry->register(
            PackageUploadJob::TYPE,
            new PackageUploadJob(
                static fn (): PackageUploader => new PackageUploader(
                    new MigrationStore($options),
                    $cloud->mode(),
                    static fn (): ?CloudClient => $cloud->client(),
                    static fn (): ?string => (new CloudExportPort($export))->path(),
                    $storeClock
                ),
                $queue
            ),
            PackageUploadJob::MAX_ATTEMPTS
        );
        $import = new NativeImport(
            $importer,
            new NativeComments($db, $tables),
            $types,
            $queue,
            $scheduler,
            $jobRows,
            new JobLogQuery($db, $tables),
            // Only in local mode: in cloud mode the comments live in the cloud (cloud-mode.md §3.6).
            static fn (): bool => $cloud->mode()->isLocal()
        );
        $migrations = new MigrationRunner($options, $lock, Migrations::all($db, $options));
        // What the plugin costs the server (stage 10): the Usage tab and the Site Health checks read it.
        $usageReport = UsageServices::report($db, $tables, $jobRows, $cloud->mode());
        // The counts of the posts lists' column and of themes (task 3.15, decision D139): never the cloud's public
        // `/posts/stats`, which counts a view for every post it is asked about.
        $localCounts = new PostCommentCounts($db, $tables);
        $commentCounts = new CommentCounts(
            $types,
            $localCounts,
            new CloudCommentCounts($cloud->seoSnapshots(), $clientId),
            static fn (): bool => CloudMode::CLOUD === $cloud->mode()->current()
        );
        $status = new StatusPage(
            new StatusCollector(
                self::version(),
                plugin_dir_path($pluginFile),
                $migrations,
                $clientId,
                $posts,
                $published,
                $types,
                $jobRows,
                new WordPressObjectCache(),
                new SecretAudit(new SiteSettingsStore($options, $cipher), $options, $cipher, $keys),
                $import,
                static fn (): CloudSummary => CloudSummary::read($cloud, $syncStatus, $options),
                // AI moderation that is on while nothing can answer publishes comments unchecked: the screen says so.
                // In cloud mode Quelora Cloud moderates.
                static function () use ($options, $cipher, $cloud): ?string {
                    $settings = (new SiteSettingsStore($options, $cipher))->load();
                    if (CloudMode::CLOUD === $cloud->mode()->current() || !$settings->moderation()->active(true)) {
                        return null;
                    }

                    return LlmProviders::analysis(new WordPressAiClient(), null)
                        ->state($settings->module('moderation'));
                }
            ),
            new StatusView($clock)
        );
        // The app draws the gamification section itself, on or off, while the plugin's extension is known (task 7.7).
        $appScreens = static fn (): array => isset($extensions->known()[GamificationExtension::ID])
            ? [AdminBootstrap::GAMIFICATION]
            : [];
        $menu = new AdminMenu(
            new AdminPage(new AdminAssets(
                plugin_dir_path($pluginFile),
                plugin_dir_url($pluginFile),
                new AdminBootstrap(
                    self::version(),
                    new SetupState($options),
                    $points,
                    $appScreens,
                    $cloud->mode(),
                    $cloud->status(),
                    $cloud->syncPause(),
                    new UserNotices(
                        self::version(),
                        static fn (): bool => $localCounts->atLeast(UserNotices::REVIEW_COMMENTS)
                    ),
                    new ClosedComments($types)
                ),
                $points
            )),
            $status
        );

        return new self(
            $pluginFile,
            $migrations,
            $options,
            new MigrationErrorNotice($options),
            $clock,
            self::profileHooks(
                new ProfileRepository($db, $tables, $storeClock),
                $storeClock,
                $guard,
                $relationsJob,
                DomainEvents::withProfiles(
                    $points,
                    new Transaction($db),
                    $ids,
                    $storeClock,
                    new ProfileRepository($db, $tables, $storeClock)
                )
            ),
            new PostHooks($postSync, $guard),
            $jwtSecret,
            new TokenMintEndpoint(
                new TokenIssuer(
                    new ModeTokenKey(
                        $cloud->mode(),
                        new LocalTokenKey($jwtSecret, static fn (): string => $issuer->url()),
                        new CloudTokenKey($cloud->store())
                    ),
                    $clock
                ),
                new WordPressUsers(),
                new ActiveAccounts(),
                static function (UserIdentity $user) use ($profileSync): void {
                    $profileSync->minted($user);
                }
            ),
            $scheduler,
            self::publicApi(
                $db,
                $tables,
                $options,
                $clientId,
                $storeClock,
                $ids,
                $jwtSecret,
                $issuer,
                $clock,
                self::captcha(new SiteSettingsStore($options, $cipher)),
                $queue,
                $points
            ),
            new PostBackfill($queue, $types, $options, self::version(), $guard),
            $clientId,
            $menu,
            self::frontend(
                $pluginFile,
                $options,
                $cipher,
                $types,
                $posts,
                $clientId,
                new ProfileRepository($db, $tables, $storeClock),
                new ThreadQuery($db, $tables),
                $storeClock,
                $cloud,
                $points,
                $queue,
                new BlockListsQuery($db, $tables)
            ),
            self::adminApi(
                $options,
                $cipher,
                $posts,
                $provisioner,
                $entityLookup,
                $ids,
                $storeClock,
                self::moderationRoutes($db, $tables, $options, $storeClock, $ids, $queue, $points),
                new StatsRoutes($db, $tables, $options, $storeClock),
                new JobRoutes($db, $tables, $queue, $switches, $scheduler, $storeClock, $syncStatus, $points),
                new CloudRoutes(
                    $db,
                    $tables,
                    $cloud,
                    $clientId,
                    $syncStatus,
                    $export,
                    $cloudImport,
                    $cloudFetch,
                    $uploadJobs
                ),
                new UsageController($usageReport, new TopReaders(
                    static fn (int $since, int $limit): array
                        => (new ReadCountRepository($db, $tables))->topReaders($since, $limit),
                    self::blockList($options),
                    static fn (): int => time(),
                    static fn (): int => RateEventPrune::readRetention(),
                    static fn (): string => ReadLimiter::modeFor(new WordPressObjectCache(), self::apcuCounters())
                )),
                $points,
                $extensions,
                $pluginFile,
                static fn (): PushController => self::pushController($db, $tables, $storeClock, $cloud->mode()),
                $import
            ),
            new PostEditor(
                new BuildAsset(plugin_dir_path($pluginFile), plugin_dir_url($pluginFile)),
                new AdminBootstrap(self::version(), new SetupState($options)),
                $types,
                $posts,
                new SitePostConfigStore($options)
            ),
            $import,
            self::privacyTools(
                $db,
                $tables,
                $storeClock,
                new Transaction($db),
                new WordPressObjectCache(),
                MemberErasure::BATCH,
                PersonalDataExporter::PAGE,
                $points
            ),
            new RateEventPrune(new RateEventRepository($db, $tables), $storeClock, $guard),
            $cloud,
            new CloudSyncHooks(
                $cloud->mode(),
                $queue,
                $types,
                new WordPressUsers(),
                $guard,
                new CloudPostVisibility(),
                $importingUsers
            ),
            $extensions,
            new CloudPrivacyTools(
                static fn (): ?CloudClient => $cloud->client(),
                $cloud->status(),
                $cloud->seoSnapshots()
            ),
            $export,
            $cloudImport,
            $commentCounts,
            new CommentsNumber($types, $commentCounts),
            new CommentsColumn($types, $commentCounts, $localCounts),
            UsageServices::hooks($db, $tables, $jobRows, $storeClock, $guard),
            new UsageSiteHealth(static fn (): array => $usageReport->read(UsageSummary::WEEK_DAYS)),
            $uploadJobs,
            $cloudFetch
        );
    }

    /**
     * The registry of the extensions: the plugin's own (gamification, decision D92) and those other plugins add with
     * the `quelora_comments_extensions` filter (specs/gamification.md §11.1). Public so the integration tests and the
     * uninstaller build what the plugin builds. Building it reads nothing.
     *
     * @param ExtensionPoints        $points     Receives the registrations of the extensions that are on.
     * @param JobQueue|null          $queue      The job queue the extensions' jobs use; null where no job runs.
     * @param ObjectIdGenerator|null $ids        The request's id generator; null for a new one.
     * @param string|null            $pluginFile The plugin's main file, for what the widget loads of an extension;
     *                                           null where no page or route is served (the uninstaller).
     */
    public static function extensions(
        wpdb $db,
        OptionStore $options,
        ExtensionPoints $points,
        ?JobQueue $queue = null,
        ?ObjectIdGenerator $ids = null,
        ?string $pluginFile = null
    ): ExtensionRegistry {
        $clock = static fn (): int => time();
        $gamification = new GamificationExtension(
            $db,
            $options,
            new SystemClock(),
            $ids ?? ObjectIdGenerator::fromSystem(),
            // The server's error log: the lines name a class, no personal data.
            ServerLog::writer(),
            $queue,
            null,
            null,
            null,
            null === $pluginFile ? null : GamificationWidget::ofPlugin(
                $pluginFile,
                // The build's version, as the widget's other files carry it (read only when the chunk is listed).
                static fn (): string => (new WidgetAssets($pluginFile, self::version()))->version()
            )
        );

        return new ExtensionRegistry(
            $options,
            $points,
            static fn (string $name): Lock => new OptionLock($db, $name, ExtensionRegistry::LOCK_TTL, $clock),
            // The server's error log: the lines name an extension, a class and a source line, no personal data.
            ServerLog::writer(),
            $clock,
            [$gamification],
            static fn (array $extensions): mixed => apply_filters(ExtensionRegistry::FILTER, $extensions)
        );
    }

    /**
     * Registers the cloud sync jobs (stage 5.4, specs/cloud-mode.md §6.4) and pauses them while the cloud refuses the
     * site's key, and those that send site data while its current terms are not accepted (D149) or while the site's
     * tenant is suspended (D150). Public so the integration tests register them on a registry of their own.
     */
    public static function registerCloudJobs(
        JobRegistry $registry,
        CloudServices $cloud,
        wpdb $db,
        JobQueue $queue,
        CloudProfileSync $profileSync,
        PublishedPostIds $published,
        WordPressPosts $wordPressPosts,
        EnabledPostTypes $types
    ): void {
        $gate = $cloud->syncGate();
        $profiles = new CloudProfiles(new WordPressUsers(), $profileSync);
        $posts = new CloudPostItems($wordPressPosts, $types, new CloudPostVisibility());
        $attempts = CloudSyncJobs::MAX_ATTEMPTS;
        $registry->register(CloudPostUpsertJob::TYPE, new CloudPostUpsertJob($gate, $posts), $attempts);
        $registry->register(CloudPostStatusJob::TYPE, new CloudPostStatusJob($gate), $attempts);
        $registry->register(CloudProfileUpsertJob::TYPE, new CloudProfileUpsertJob($gate, $profiles), $attempts);
        $registry->register(
            CloudProfileEraseJob::TYPE,
            new CloudProfileEraseJob($gate, $queue, $cloud->seoSnapshots()),
            CloudSyncJobs::ERASE_MAX_ATTEMPTS
        );
        $registry->register(
            CloudSeoRefreshJob::TYPE,
            new CloudSeoRefreshJob($gate, $cloud->seoSnapshots(), $types, static fn (): int => time()),
            CloudSeoRefreshJob::MAX_ATTEMPTS
        );
        $registry->register(
            CloudBackfillJob::TYPE,
            new CloudBackfillJob($gate, $published, $posts, new SiteUserIds($db), $profiles, $queue),
            $attempts
        );
        $pause = $cloud->syncPause();
        $registry->pauseWhile(static fn (): bool => $pause->isPaused(), CloudSyncJobs::TYPES);
        // Nothing more of the site's data goes to the cloud while its current terms are not accepted (decision D149):
        // the sending jobs wait, attempts untouched, until an administrator accepts them in the Cloud tab.
        $terms = $cloud->terms();
        $registry->pauseWhile(static fn (): bool => !$terms->current(), CloudSyncJobs::SENDING);
        // Nor while the site's tenant is suspended (decision D150): the cloud refuses the sync routes, so the sending
        // jobs wait, attempts untouched, until the tenant is known to be active again.
        $mode = $cloud->mode();
        $status = $cloud->status();
        $registry->pauseWhile(
            static fn (): bool => CloudMode::CLOUD === $mode->current() && $status->tenantSuspended(),
            CloudSyncJobs::SENDING
        );
    }

    /**
     * The importer of native WordPress comments (stage 4.8). Public so the integration tests import with what the
     * plugin builds, inside their own transaction.
     *
     * @param Transaction $transaction One transaction per imported comment.
     */
    public static function nativeImporter(
        wpdb $db,
        TableRegistry $tables,
        Clock $clock,
        ObjectIdGenerator $ids,
        PostProvisioner $posts,
        EnabledPostTypes $types,
        Transaction $transaction
    ): NativeCommentImporter {
        $counters = new Counters($db, $tables);
        $profiles = new ProfileRepository($db, $tables, $clock);
        $users = new WordPressUsers();
        $names = new UniqueNameGenerator(
            static fn (string $name): bool => $profiles->nameExists($name),
            static fn (int $min, int $max): int => random_int($min, $max),
            $clock
        );
        // Decision D74: new profiles see the widget in the site's language when it ships one.
        $interface = static fn (): string => InterfaceLanguage::forLocale(get_locale());

        return new NativeCommentImporter(
            new NativeComments($db, $tables),
            new CommentImportRepository($db, $tables, $clock),
            new CommentRepository($db, $tables, $counters, $transaction, $clock),
            new PostRepository($db, $tables, $counters, $clock),
            $posts,
            new WordPressPosts(),
            $types,
            new CommentAuthors(
                new UserProfiles($profiles),
                $users,
                new ProfileProvisioner(
                    $profiles,
                    new UserProfiles($profiles),
                    $names,
                    new PicturePolicy(static fn (): string => $users->uploadsBaseUrl()),
                    $ids,
                    $clock,
                    $interface
                ),
                new GuestProfile(
                    $profiles,
                    $names,
                    $ids,
                    $clock,
                    static fn (): string => __('Guest', 'quelora-comments'),
                    $interface
                )
            ),
            new NativeText(new TextCleaner(static fn (string $text): string => wp_strip_all_tags($text))),
            $transaction,
            new CacheService(new WordPressObjectCache()),
            $ids,
            // Decision D13: comments carry the site's language.
            static fn (): string => substr(get_locale(), 0, 2)
        );
    }

    /**
     * The cloud connection's objects (stage 5), over WordPress's HTTP API. Public so the integration tests build what
     * the plugin builds.
     */
    public static function cloudServices(
        OptionStore $options,
        SecretCipher $cipher,
        ClientId $clientId,
        ?JobQueue $queue = null
    ): CloudServices {
        return new CloudServices(
            $options,
            $cipher,
            $clientId,
            new WordPressRemoteHttp(),
            static fn (CloudConfigVersion $version): AdminSite => new WordPressAdminSite(
                new SiteDescription(
                    $options,
                    static fn (): string => wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
                    static fn (): string => (string) wp_parse_url(home_url(), PHP_URL_HOST)
                ),
                new SetupState($options),
                new WordPressAuthUrls(),
                $version,
                new SiteSettingsStore($options, $cipher)
            ),
            // A switch to cloud mode sends every post and user (cloud-mode.md §6.5 step 3).
            null === $queue ? null : static function () use ($queue): void {
                $queue->enqueue(CloudBackfillJob::TYPE, CloudBackfillJob::payload());
            },
            // A switch back reconciles the posts trashed or deleted in WordPress meanwhile (D157). Not enqueueOnce():
            // a continuation left from an earlier way back would skip the posts before its cursor.
            null === $queue ? null : static function () use ($queue): void {
                $queue->enqueue(PostReconcileJob::TYPE, PostReconcileJob::payload());
            }
        );
    }

    /**
     * The `wp quelora-comments mode` command over WP-CLI's output.
     */
    private static function modeCommand(
        CloudServices $cloud,
        ?\Closure $export,
        ?MigrationUpload $upload
    ): ModeCommand {
        return new ModeCommand(
            $cloud->mode(),
            static function () use ($cloud, $export, $upload): CloudMigration {
                global $wpdb;
                if (null === $export) {
                    throw new \LogicException('The export is not built.');
                }

                return ImportServices::migration(
                    $cloud,
                    $export,
                    $wpdb,
                    new TableRegistry($wpdb->prefix),
                    new WordPressOptionStore(),
                    $upload
                );
            },
            static function (string $message): void {
                WP_CLI::log($message);
            },
            static function (string $message): void {
                WP_CLI::success($message);
            },
            static function (string $message): void {
                WP_CLI::error($message);
            },
            static function (string $message): void {
                WP_CLI::warning($message);
            },
            static function (): void {
                do_action(JobScheduler::RUN_HOOK);
            },
            static fn (): int => time(),
            static function (string $method, string $path, ?array $body): array {
                $request = new \WP_REST_Request($method, AdminAccess::BASE . $path);
                // As the admin app: WP-CLI's `--user`, with the REST nonce (specs/admin-api.md §0.2).
                $request->set_header('X-WP-Nonce', wp_create_nonce(AdminAccess::NONCE_ACTION));
                if (null !== $body) {
                    $request->set_header('Content-Type', 'application/json');
                    $request->set_body((string) wp_json_encode($body));
                }
                $response = rest_do_request($request);
                $data = $response->get_data();

                return [$response->get_status(), is_array($data) ? $data : []];
            },
            static function (?string $variable): string {
                if (null !== $variable) {
                    return (string) getenv($variable);
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- WP-CLI's input.
                return (string) file_get_contents('php://stdin');
            },
            static function (int $after, int $limit): array {
                global $wpdb;

                return self::postReconciler($wpdb)->batch($after, $limit);
            },
            null,
            static function (): void {
                global $wpdb;
                $recount = new CounterRecount(
                    $wpdb,
                    new TableRegistry($wpdb->prefix),
                    new CacheService(new WordPressObjectCache())
                );
                foreach (CounterRecount::PASSES as $pass) {
                    $after = '';
                    do {
                        $batch = $recount->batch($pass, $after, 1000);
                        $after = $batch['last'];
                    } while ($batch['more']);
                }
            }
        );
    }

    /**
     * The reconcile of the posts trashed or deleted in WordPress while the site was in cloud mode (decision D157), as
     * the `posts-reconcile` job runs it. Public so the integration tests run what WP-CLI runs.
     */
    public static function postReconciler(wpdb $db): PostReconciler
    {
        $tables = new TableRegistry($db->prefix);
        $clock = new SystemClock();
        $posts = new PostRepository($db, $tables, new Counters($db, $tables), $clock);
        $provisioner = new PostProvisioner(
            $posts,
            new WordPressPosts(),
            new EntityLookup($db),
            EnabledPostTypes::ofSite(new WordPressOptionStore()),
            ObjectIdGenerator::fromSystem(),
            $clock
        );

        return new PostReconciler($db, $posts, new PostSync($posts, $provisioner));
    }

    /**
     * The `wp quelora-comments cloud-import` command over WP-CLI's output.
     *
     * @param \Closure(): CloudImport          $import
     * @param (\Closure(): CloudFetch)|null  $fetch
     */
    private static function cloudImportCommand(\Closure $import, ?\Closure $fetch): CloudImportCommand
    {
        return new CloudImportCommand(
            $import,
            static function (string $message): void {
                WP_CLI::log($message);
            },
            static function (string $message): void {
                WP_CLI::success($message);
            },
            static function (string $message): void {
                WP_CLI::error($message);
            },
            static function (string $message): void {
                WP_CLI::warning($message);
            },
            static function (): void {
                do_action(JobScheduler::RUN_HOOK);
            },
            static fn (): int => time(),
            $fetch
        );
    }

    /**
     * The `wp quelora-comments import` command over WP-CLI's output.
     */
    private static function importCommand(NativeImport $import): ImportCommand
    {
        return new ImportCommand(
            $import,
            static function (string $message): void {
                WP_CLI::log($message);
            },
            static function (string $message): void {
                WP_CLI::success($message);
            },
            static function (string $message): void {
                WP_CLI::error($message);
            }
        );
    }

    /**
     * The front end: the widget's anchor in place of WordPress's comments, with the post's latest comments for readers
     * without JavaScript, its configuration and loader, and the logged-in hint cookie of the token flow.
     */
    private static function frontend(
        string $pluginFile,
        OptionStore $options,
        SecretCipher $cipher,
        EnabledPostTypes $types,
        PostRepository $posts,
        ClientId $clientId,
        ProfileRepository $profiles,
        ThreadQuery $threads,
        Clock $clock,
        CloudServices $cloud,
        ExtensionPoints $extensions,
        JobQueue $queue,
        BlockListsQuery $blockLists
    ): Frontend {
        $page = new ActivePage($types, $posts);
        $cache = new CacheService(new WordPressObjectCache());
        // Built as PublicRoutes builds it, so the list reads the body the API caches for guests.
        $pages = new ThreadPages(
            $threads,
            new CommentPresenter(
                $profiles,
                static fn (): string => __('This comment was removed.', 'quelora-comments')
            ),
            $cache,
            $clock
        );
        $remote = new WidgetConfig(
            new SiteSettingsStore($options, $cipher),
            new SitePostConfigStore($options),
            new WordPressAuthUrls(),
            self::version(),
            $extensions,
            new PushKeys($options, $cipher)
        );
        $anchors = new AnchorPlacement(
            $page,
            __DIR__ . '/Frontend/templates/comments.php',
            new RecentComments(
                $posts,
                $pages,
                new SitePostConfigStore($options),
                null,
                new CloudRecentComments(
                    $cloud->mode(),
                    $clientId,
                    $cloud->seoSnapshots(),
                    $queue,
                    static fn (): int => time(),
                    static fn (): bool => $cloud->status()->tenantSuspended()
                )
            ),
            static fn (): bool => $remote->inlineDesktop()
        );
        $config = new PageConfig(
            $clientId,
            $remote,
            new WidgetAssets($pluginFile, self::version()),
            $cloud->widget(self::version()),
            $extensions
        );

        $mode = $cloud->mode();

        return new Frontend(
            $anchors,
            new WidgetLoader($page, $config, $anchors, $pluginFile, self::version()),
            new LoginHint(),
            new EmailUnsubscribe(self::unsubscribeLinks(), $profiles, $cache),
            new SiteBlocks(
                $blockLists,
                $types,
                new SitePostConfigStore($options),
                $cache,
                $clock,
                new BuildAsset(plugin_dir_path($pluginFile), plugin_dir_url($pluginFile)),
                plugin_dir_path($pluginFile),
                plugin_dir_url($pluginFile),
                self::version(),
                static fn (): bool => CloudMode::CLOUD === $mode->current()
            ),
            new SiteVerificationProof(
                $cloud->siteVerification(),
                static fn (): string => (string) wp_parse_url(home_url('/'), PHP_URL_PATH)
            )
        );
    }

    /**
     * The job that sends a notification e-mail (specs/services.md §15). Public so the integration tests run the job
     * the plugin registers.
     */
    public static function notificationEmailJob(wpdb $db, TableRegistry $tables, Clock $clock): NotificationEmailJob
    {
        $counters = new Counters($db, $tables);
        $transaction = new Transaction($db);

        return new NotificationEmailJob(
            new ProfileRepository($db, $tables, $clock),
            new CommentRepository($db, $tables, $counters, $transaction, $clock),
            new PostRepository($db, $tables, $counters, $clock),
            new EmailMessages(dirname(__DIR__) . '/languages/quelora'),
            self::notificationEmailComposer($clock),
            self::unsubscribeLinks(),
            new WordPressMail(),
            new FollowRepository($db, $tables, $counters, $transaction, $clock, ObjectIdGenerator::fromSystem()),
            new FollowingSwitch(new SiteSettingsStore(
                new WordPressOptionStore(),
                new SecretCipher(new WordPressKeySource())
            ))
        );
    }

    /**
     * Composes the notification e-mails, for the job and for Settings → E-mail notifications (specs/services.md §15.8,
     * decision D155): texts, template, branding and developer filters. Public so the integration tests compose what
     * the plugin sends.
     */
    public static function notificationEmailComposer(Clock $clock): NotificationEmailComposer
    {
        return new NotificationEmailComposer(
            new EmailMessages(dirname(__DIR__) . '/languages/quelora'),
            new NotificationTemplate(),
            new WordPressMail(),
            new EmailBranding(new WordPressOptionStore()),
            $clock
        );
    }

    /**
     * The job that sends a Web Push notification (decision D141). Public so the integration tests run the job the
     * plugin registers.
     */
    public static function pushNotificationJob(
        wpdb $db,
        TableRegistry $tables,
        Clock $clock,
        JobQueue $queue,
        ?RemoteHttp $http = null
    ): PushNotificationJob {
        $counters = new Counters($db, $tables);
        $transaction = new Transaction($db);
        $options = new WordPressOptionStore();
        $subscriptions = new PushSubscriptionRepository($db, $tables, $clock, ObjectIdGenerator::fromSystem());
        $mode = new CloudMode($options);
        $keys = self::pushKeys();

        return new PushNotificationJob(
            new ProfileRepository($db, $tables, $clock),
            new CommentRepository($db, $tables, $counters, $transaction, $clock),
            new PostRepository($db, $tables, $counters, $clock),
            new FollowRepository($db, $tables, $counters, $transaction, $clock, ObjectIdGenerator::fromSystem()),
            new FollowingSwitch(new SiteSettingsStore($options, new SecretCipher(new WordPressKeySource()))),
            $subscriptions,
            self::pushDelivery($subscriptions, $http),
            new EmailMessages(dirname(__DIR__) . '/languages/quelora'),
            new WordPressMail(),
            $queue,
            static fn (): bool => CloudMode::CLOUD !== $mode->current() && $keys->enabled(),
            static fn (): string => (string) get_site_icon_url(192)
        );
    }

    /**
     * The Push section of the Settings tab (decision D141).
     */
    private static function pushController(
        wpdb $db,
        TableRegistry $tables,
        Clock $clock,
        CloudMode $mode
    ): PushController {
        $subscriptions = new PushSubscriptionRepository($db, $tables, $clock, ObjectIdGenerator::fromSystem());

        return new PushController(
            self::pushKeys(),
            $subscriptions,
            new UserProfiles(new ProfileRepository($db, $tables, $clock)),
            self::pushDelivery($subscriptions),
            $mode,
            static fn (): int => get_current_user_id(),
            static fn (): string => home_url('/')
        );
    }

    /**
     * The site's VAPID keys and push switch (decision D141).
     */
    public static function pushKeys(): PushKeys
    {
        return new PushKeys(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource()));
    }

    /**
     * Sends Web Push batches (decision D141), with pushSubject() as the VAPID contact.
     */
    public static function pushDelivery(
        PushSubscriptionRepository $subscriptions,
        ?RemoteHttp $http = null
    ): PushDelivery {
        $host = wp_parse_url(home_url(), PHP_URL_HOST);

        return new PushDelivery(
            self::pushKeys(),
            new PushTransport(
                $http ?? new WordPressRemoteHttp(),
                new PayloadCipher(),
                PushEndpoint::forSite(is_string($host) && '' !== $host ? $host : null)
            ),
            $subscriptions,
            static fn (): string => self::pushSubject()
        );
    }

    /**
     * The VAPID `sub` claim (RFC 8292): the site's home address, never an e-mail address. The token goes to the push
     * service a browser chose, so it carries nothing the site would not show any visitor. Push only works on sites
     * served over HTTPS (browsers allow service workers on secure origins only), so the address is an `https:` URL
     * there. The `quelora_comments_push_subject` filter may replace it with another `https:` or `mailto:` URL.
     */
    public static function pushSubject(): string
    {
        $subject = home_url('/');
        $filtered = apply_filters('quelora_comments_push_subject', $subject);

        $valid = is_string($filtered) && 1 === preg_match('#^(https://|mailto:)\S+$#i', $filtered);

        return $valid ? $filtered : $subject;
    }

    /**
     * The unsubscribe links of notification e-mails: signed with a key derived from the `auth` salt, answered on the
     * home page (EmailUnsubscribe). Public so the integration tests check the links the plugin sends.
     */
    public static function unsubscribeLinks(): UnsubscribeLinks
    {
        return new UnsubscribeLinks(
            static fn (): string => wp_salt('auth'),
            static fn (): string => home_url('/')
        );
    }

    /**
     * The running plugin version (the constant the plugin file defines).
     */
    private static function version(): string
    {
        return defined('QUELORA_COMMENTS_VERSION') ? (string) QUELORA_COMMENTS_VERSION : '';
    }

    /**
     * The admin REST API (`/wp-json/quelora/v1/admin`) of the wp-admin app. Route tasks add their controllers in
     * adminControllers().
     *
     * @param \Closure(): PushController $push   The Push section's controller (decision D141), built with the others.
     * @param NativeImport               $import The import of native comments (the setup wizard's last step).
     */
    private static function adminApi(
        OptionStore $options,
        SecretCipher $cipher,
        PostRepository $posts,
        PostProvisioner $provisioner,
        EntityLookup $entityLookup,
        ObjectIdGenerator $ids,
        Clock $clock,
        ModerationRoutes $moderation,
        StatsRoutes $stats,
        JobRoutes $jobs,
        CloudRoutes $cloud,
        UsageController $usage,
        ExtensionPoints $points,
        ExtensionRegistry $extensions,
        string $pluginFile,
        \Closure $push,
        NativeImport $import
    ): AdminApi {
        $access = new AdminAccess();
        // The server's error log: the lines name an exception class and a source line, no personal data.
        $report = ServerLog::writer();
        $api = new AdminApi(
            new AdminRouteRegistrar(
                $access,
                $report,
                // Cloud mode: the route's cloud policy answers instead of its controller (specs/cloud-mode.md §3).
                /** @param WP_REST_Request<array<string, mixed>> $request */
                static fn (AdminRoute $route, WP_REST_Request $request): ?WP_REST_Response
                    => $cloud->answer($route, $request)
            ),
            $access
        );

        // Built when the REST API starts, not on every page view (docs/performance.md).
        $api->addLater(static fn (): array => [
            ...self::adminControllers(
                $options,
                $cipher,
                $posts,
                $provisioner,
                $entityLookup,
                $ids,
                $clock,
                $moderation,
                $stats,
                $jobs,
                $cloud,
                $usage,
                $pluginFile,
                $import
            ),
            // The Push section of the Settings tab (decision D141).
            $push(),
            // Every known extension's settings, on or off (specs/gamification.md §6.1), and the routes of those on.
            ...$extensions->settingsControllers(),
            ...$points->adminControllers(),
        ]);

        return $api;
    }

    /**
     * The controllers of the admin REST API.
     *
     * @return list<AdminController>
     */
    private static function adminControllers(
        OptionStore $options,
        SecretCipher $cipher,
        PostRepository $posts,
        PostProvisioner $provisioner,
        EntityLookup $entityLookup,
        ObjectIdGenerator $ids,
        Clock $clock,
        ModerationRoutes $moderation,
        StatsRoutes $stats,
        JobRoutes $jobs,
        CloudRoutes $cloud,
        UsageController $usage,
        string $pluginFile,
        NativeImport $import
    ): array {
        $settings = new SiteSettingsStore($options, $cipher);
        $postConfig = new SitePostConfigStore($options);
        $description = new SiteDescription(
            $options,
            static fn (): string => wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
            static fn (): string => (string) wp_parse_url(home_url(), PHP_URL_HOST)
        );
        $client = new SiteClient(
            $settings,
            $postConfig,
            $description,
            static fn (): string => untrailingslashit(rest_url(ApiIssuer::REST_NAMESPACE)),
            static fn (): string => home_url()
        );
        $controllers = [
            new ClientsController($client, $settings, $postConfig, $description),
            new QuickSetupController($client, $settings, $description, new SetupState($options)),
            new PostFormController(
                $posts,
                $provisioner,
                $postConfig,
                new PostEditRights($posts, $entityLookup),
                $ids,
                $clock
            ),
            new PostListController($posts, $postConfig),
            new PostTrashController($posts, $postConfig, new CacheService(new WordPressObjectCache())),
            new ProviderTestsController(
                $settings,
                LlmProviders::analysis(new WordPressAiClient(), new TokenUsage($options, $clock)),
                ToxicityProviders::analysis(
                    new WordPressRemoteHttp(),
                    apply_filters(ToxicityProviders::TIMEOUT_FILTER, ToxicityProviders::DEFAULT_TIMEOUT)
                )
            ),
            // Settings → AI moderation: whether WordPress's AI Client can answer, and where to set a provider up.
            new AiModerationController(
                $settings,
                LlmProviders::analysis(new WordPressAiClient(), null),
                static fn (): string => WordPressAiClient::connectorsUrl()
            ),
        ];

        return [
            ...$controllers,
            ...$moderation->controllers(),
            ...$stats->controllers(),
            ...$jobs->controllers(),
            ...$cloud->controllers(),
            // "Delete all data on uninstall" on the Settings tab (task 6.6).
            new UninstallController($options),
            // What the plugin costs the server and its top readers (stage 10).
            $usage,
            // Settings → E-mail notifications: branding, preview and test e-mail (decision D155).
            new EmailSettingsController(
                new EmailBranding($options),
                self::notificationEmailComposer($clock),
                new EmailMessages(dirname(__DIR__) . '/languages/quelora'),
                new WordPressMail(),
                self::unsubscribeLinks(),
                new CloudMode($options),
                static fn (): int => get_current_user_id(),
                static fn (): int => time()
            ),
            // Cloud tab → Site verification: the token the portal reads to adopt the site (decision D156).
            new SiteVerificationController(
                new SiteVerification($options, static fn (): int => time()),
                static fn (): string => home_url(SiteVerificationProof::FILE),
                static fn (): string => home_url('/')
            ),
            // Settings → Access protection: read limits and block list (task 6.9, decision D140).
            new AccessController(
                new AccessSettings($options),
                self::blockList($options),
                static fn (): string => ReadLimiter::modeFor(new WordPressObjectCache(), self::apcuCounters()),
                static fn (): string => ClientIp::current()
            ),
            // The app shell's notice slot: dismissals and "What's new" (task 5.9).
            new NoticesController(
                new UserNotices(self::version()),
                new WhatsNew(plugin_dir_path($pluginFile) . 'readme.txt'),
                self::version(),
                static fn (): int => get_current_user_id()
            ),
            // The setup wizard's offer to import the native WordPress comments (task 4.8).
            new NativeImportController($import),
        ];
    }

    /**
     * The public REST API (`/wp-json/quelora/v1`) and the checks every route runs. Route tasks add their
     * controllers in PublicRoutes.
     *
     * @param \Closure(): int $time    Returns the current Unix time.
     * @param CaptchaCheck     $captcha The captcha check of comment and reply creation.
     * @param JobQueue         $jobs    The job queue (notification e-mails).
     * @param ExtensionPoints  $extensions What the extensions that are on add to the routes, and their own routes.
     */
    private static function publicApi(
        wpdb $db,
        TableRegistry $tables,
        OptionStore $options,
        ClientId $clientId,
        Clock $clock,
        ObjectIdGenerator $ids,
        JwtSecretStore $jwtSecret,
        ApiIssuer $issuer,
        \Closure $time,
        CaptchaCheck $captcha,
        JobQueue $jobs,
        ExtensionPoints $extensions
    ): PublicApi {
        $cache = new WordPressObjectCache();
        $accounts = new ActiveAccounts();
        $access = new AccessSettings($options);
        $pipeline = new RequestPipeline(
            new ClientHeader($clientId),
            new RateLimiting(
                $cache,
                new IpRateLimiter($cache, $clock),
                new WriteRateLimiter(new RecentWrites($db, $tables), $clock),
                new EventRateLimiter(new RateEventRepository($db, $tables), $clock)
            ),
            new RequestAuthenticator(new TokenVerifier(
                $jwtSecret,
                static fn (): string => $issuer->url(),
                $time,
                static fn (int $userId): bool => $accounts->isActive($userId)
            )),
            $captcha,
            new HttpCaching(),
            static fn (): string => ClientIp::current(),
            // The server's error log: the lines name an exception class and a source line, no personal data.
            ServerLog::writer(),
            // Cloud mode closes the site's own API: the local community tables stay frozen (decision D96).
            static fn (Route $route): ?WP_REST_Response => (new LocalApiGate(new CloudMode($options)))->refusal($route),
            // The block list and the read limits of anonymous comment list reads (decision D140).
            self::blockList($options),
            new ReadLimiter(
                $cache,
                self::apcuCounters(),
                new ReadCountRepository($db, $tables),
                static fn () => $access->readLimits(),
                $clock
            )
        );

        // Core's CORS headers only for the site's own origins on the namespace (decision D140).
        $api = new PublicApi(new RouteRegistrar($pipeline), CorsPolicy::forSite());
        $routes = new PublicRoutes(
            $db,
            $tables,
            $options,
            $clock,
            $cache,
            new Transaction($db),
            $ids,
            $jobs,
            self::version(),
            'wp_handle_upload',
            $extensions
        );
        // Built when the REST API starts, not on every page view (docs/performance.md).
        $api->addLater(static fn (): array => [...$routes->controllers(), ...$extensions->publicControllers()]);

        return $api;
    }

    /**
     * The admin moderation routes. The public routes they borrow, to publish an approved held comment and remove
     * recordings (plan specs/audio-comments.md §6), share their transaction, so a nested write is a savepoint.
     */
    private static function moderationRoutes(
        wpdb $db,
        TableRegistry $tables,
        OptionStore $options,
        Clock $clock,
        ObjectIdGenerator $ids,
        JobQueue $jobs,
        ExtensionPoints $extensions
    ): ModerationRoutes {
        $transaction = new Transaction($db);
        $cache = new WordPressObjectCache();

        return new ModerationRoutes(
            $db,
            $tables,
            $options,
            $clock,
            $cache,
            $transaction,
            $ids,
            $extensions,
            new PublicRoutes(
                $db,
                $tables,
                $options,
                $clock,
                $cache,
                $transaction,
                $ids,
                $jobs,
                self::version(),
                'wp_handle_upload',
                $extensions
            )
        );
    }

    /**
     * The block list of the public API (decision D140), stored in the access option.
     */
    public static function blockList(OptionStore $options): BlockList
    {
        return new BlockList(new AccessSettings($options), static fn (): int => time());
    }

    /**
     * APCu's counters for the read limits when APCu is enabled, else null (decision D140). The prefix keeps this
     * site's keys apart from other sites on the same PHP pool and from the other sites of a network.
     */
    private static function apcuCounters(): ?ApcuCounters
    {
        if (!ApcuCounters::available()) {
            return null;
        }

        return new ApcuCounters('quelora:' . substr(md5(ABSPATH . '|' . get_current_blog_id()), 0, 12) . ':');
    }

    /**
     * The captcha check of comment and reply creation with the site's saved settings and the real providers
     * (decision D29). The settings are read when a request is checked, not when the routes are built. Public so the
     * integration tests check the requests with the check the plugin builds.
     */
    public static function captcha(SiteSettingsStore $settings): SiteCaptcha
    {
        return new SiteCaptcha(
            static fn () => $settings->load()->captcha(),
            CaptchaProviders::verifiers(
                new MeteredRemoteHttp(new WordPressRemoteHttp(), ExternalSpend::CAPTCHA),
                apply_filters(CaptchaProviders::TIMEOUT_FILTER, CaptchaProviders::DEFAULT_TIMEOUT),
                apply_filters(CaptchaProviders::MIN_SCORE_FILTER, RecaptchaVerifier::DEFAULT_MIN_SCORE),
                // Finding S-18: an answer must name one of the site's hosts.
                static fn (): array => CaptchaHosts::current()
            ),
            // The server's error log: the line names the provider's failure, no token, key or address.
            ServerLog::writer()
        );
    }

    /**
     * The personal data exporters and eraser (stage 4.9). Public so the integration tests build them as the plugin
     * does, inside their own transaction and with small pages.
     *
     * @param Transaction $transaction Transactions of the erasure's writes.
     * @param ObjectCache $cache       The cache whose versions the erasure bumps.
     * @param int         $batch       Rows erased per eraser page.
     * @param int         $page        Rows per exporter page.
     * @param ExtensionPoints|null $extensions The extensions' personal data and listeners; null for none.
     */
    public static function privacyTools(
        wpdb $db,
        TableRegistry $tables,
        Clock $clock,
        Transaction $transaction,
        ObjectCache $cache,
        int $batch = MemberErasure::BATCH,
        int $page = PersonalDataExporter::PAGE,
        ?ExtensionPoints $extensions = null
    ): PrivacyTools {
        $ids = ObjectIdGenerator::fromSystem();
        $counters = new Counters($db, $tables);
        $profiles = new ProfileRepository($db, $tables, $clock);
        $comments = new CommentRepository($db, $tables, $counters, $transaction, $clock);
        $posts = new PostRepository($db, $tables, $counters, $clock);
        $reports = new ReportRepository($db, $tables, $transaction, $clock, $ids);
        $rows = new PersonalDataQuery($db, $tables);
        $versions = new CacheService($cache);
        $members = new MemberLookup(new UserProfiles($profiles));
        $erasure = new MemberErasure(
            new CommentErasure(
                $rows,
                $comments,
                new TranslationRepository($db, $tables, $ids, $clock),
                $transaction,
                $versions,
                // Decision D28: the text a removed comment shows, stored in place of the erased text.
                static fn (): string => __('This comment was removed.', 'quelora-comments'),
                new CommentAudios(new AudioRepository($db, $tables, $ids, $clock), $comments)
            ),
            self::relationErasure($db, $tables, $clock, $transaction, $ids, $versions),
            new ProfileAnonymizer(
                $profiles,
                new UniqueNameGenerator(
                    static fn (string $name): bool => $profiles->nameExists($name),
                    static fn (int $min, int $max): int => random_int($min, $max),
                    $clock
                ),
                new ImageStore($clock),
                $versions
            ),
            $batch,
            null === $extensions ? null : new ExtensionErasure($extensions),
            new SocialAccountStore()
        );

        return new PrivacyTools(
            new PersonalDataExporter(
                $members,
                new ExportItems(
                    $rows,
                    $posts,
                    $comments,
                    $profiles,
                    $reports,
                    new PushSubscriptionRepository($db, $tables, $clock, $ids),
                    new SocialAccountStore(),
                    new AudioRepository($db, $tables, $ids, $clock)
                ),
                $page,
                $extensions
            ),
            new PersonalDataEraser(
                $members,
                $erasure,
                // The server's error log: the message names tables and server errors, no personal data.
                ServerLog::writer(),
                null === $extensions
                    ? null
                    : DomainEvents::withProfiles($extensions, $transaction, $ids, $clock, $profiles)
            )
        );
    }

    /**
     * The removal of a member's relations with their counters, shared by the personal-data eraser and the deletion of
     * an account (decision D107).
     *
     * @param Transaction  $transaction Transactions of each row's removal and its counters.
     * @param CacheService $versions    The versions the removals bump.
     */
    private static function relationErasure(
        wpdb $db,
        TableRegistry $tables,
        Clock $clock,
        Transaction $transaction,
        ObjectIdGenerator $ids,
        CacheService $versions
    ): RelationErasure {
        $counters = new Counters($db, $tables);

        return new RelationErasure(
            new PersonalDataQuery($db, $tables),
            new LikeRepository($db, $tables, $counters, $transaction, $clock, $ids),
            new BookmarkRepository($db, $tables, $counters, $transaction, $clock, $ids),
            new ShareRepository($db, $tables, $counters, $transaction, $clock, $ids),
            new BlockRepository($db, $tables, $counters, $transaction, $clock, $ids),
            new FollowRepository($db, $tables, $counters, $transaction, $clock, $ids),
            new ReportRepository($db, $tables, $transaction, $clock, $ids),
            new ActivityRepository($db, $tables, $clock),
            new CommentRepository($db, $tables, $counters, $transaction, $clock),
            $versions,
            new PushSubscriptionRepository($db, $tables, $clock, $ids)
        );
    }

    /**
     * The removal of a deleted account's relations (decision D107): the first batch on `deleted_user`, the rest as
     * a job. Public so the integration tests build it as the plugin does, inside their own transaction and with
     * small batches.
     *
     * @param JobQueue    $queue       Receives the job.
     * @param Transaction $transaction Transactions of each row's removal and its counters.
     * @param ObjectCache $cache       The cache whose versions the removals bump.
     * @param int         $batch       Rows per batch.
     * @param ExtensionPoints|null $extensions The extensions' personal data, erased after the relations; null for
     *                                         none.
     */
    public static function profileRelationsEraseJob(
        wpdb $db,
        TableRegistry $tables,
        Clock $clock,
        JobQueue $queue,
        Transaction $transaction,
        ObjectCache $cache,
        int $batch = ProfileRelationsEraseJob::BATCH,
        ?ExtensionPoints $extensions = null
    ): ProfileRelationsEraseJob {
        return new ProfileRelationsEraseJob(
            new ProfileRepository($db, $tables, $clock),
            self::relationErasure(
                $db,
                $tables,
                $clock,
                $transaction,
                ObjectIdGenerator::fromSystem(),
                new CacheService($cache)
            ),
            $queue,
            $batch,
            null === $extensions ? null : new ExtensionErasure($extensions)
        );
    }

    /**
     * The callbacks that keep profiles in step with WordPress accounts. Public so the integration tests register
     * them with a relations job built inside their own transaction.
     *
     * @param ProfileRelationsEraseJob $relations Removes a deleted profile's relations.
     * @param DomainEvents|null        $events    The account deletion event; null for none.
     */
    public static function profileHooks(
        ProfileRepository $profiles,
        Clock $clock,
        HookGuard $guard,
        ProfileRelationsEraseJob $relations,
        ?DomainEvents $events = null
    ): ProfileHooks {
        $users = new WordPressUsers();
        $owners = new UserProfiles($profiles);
        $names = new UniqueNameGenerator(
            static fn (string $name): bool => $profiles->nameExists($name),
            static fn (int $min, int $max): int => random_int($min, $max),
            $clock
        );

        return new ProfileHooks(
            $users,
            new ProfileSync($profiles, $owners, new PicturePolicy(static fn (): string => $users->uploadsBaseUrl())),
            new ProfileEraser($profiles, $owners, $names, new ImageStore($clock)),
            $relations,
            $guard,
            $events
        );
    }

    /**
     * Builds the uninstaller for the current site (called from uninstall.php, once per site on multisite).
     *
     * @param wpdb $db WordPress database access, already switched to the site.
     */
    public static function uninstaller(wpdb $db): Uninstaller
    {
        $options = new WordPressOptionStore();

        return new Uninstaller(
            $options,
            $db,
            new TableRegistry($db->prefix),
            self::extensions($db, $options, new ExtensionPoints(ServerLog::writer()))
        );
    }

    /**
     * Removes the plugin's cron events from the current site (called from uninstall.php, once per site on
     * multisite). Whatever the data opt-in: once the plugin is deleted, nothing would answer them.
     */
    public static function clearScheduledEvents(): void
    {
        wp_clear_scheduled_hook(JobScheduler::RUN_HOOK);
        wp_clear_scheduled_hook(JobScheduler::PURGE_HOOK);
        wp_clear_scheduled_hook(ExportServices::EXPIRE_HOOK);
        JobScheduler::clearRecurring();
        RateEventPrune::unschedule();
        UsageHourly::unschedule();
    }

    /**
     * Registers the plugin's hooks. Called once, when WordPress loads the plugin file.
     */
    public function register(): void
    {
        register_activation_hook($this->pluginFile, [$this, 'activate']);
        register_deactivation_hook($this->pluginFile, [$this, 'deactivate']);
        add_action('plugins_loaded', [$this, 'migrateIfNeeded']);
        if (null !== $this->extensions) {
            // After the plugin's own migrations, and after other plugins added their extensions on load.
            add_action('plugins_loaded', [$this, 'bootExtensions'], 20);
        }
        add_action('admin_notices', [$this->notice, 'render']);
        if (null !== $this->menu) {
            add_action('admin_menu', [$this->menu, 'addMenu']);
            // The readme's upgrade notice under the plugin's update row (decision D102); never a site-wide notice.
            (new UpdateMessage(plugin_basename($this->pluginFile)))->register();
        }
        // Cloud mode (specs/cloud-mode.md §6.1): the cloud hooks take the place of the local ones that write community
        // data; only the entity map stays local (decision D96). In local mode no cloud hook exists.
        $cloudMode = null !== $this->cloudSync && $this->cloudSync->active();
        if (null !== $this->profiles && !$cloudMode) {
            add_action('profile_update', [$this->profiles, 'onProfileUpdate']);
            add_action('deleted_user', [$this->profiles, 'onDeletedUser']);
        }
        if (null !== $this->backfill) {
            add_action('update_option_' . OptionNames::POST_TYPES, [$this->backfill, 'onPostTypesUpdated'], 10, 2);
            add_action('add_option_' . OptionNames::POST_TYPES, [$this->backfill, 'onPostTypesAdded'], 10, 2);
        }
        if (null !== $this->posts) {
            add_action('wp_after_insert_post', [$this->posts, 'onSaved'], 10, 2);
            if (!$cloudMode) {
                add_action('trashed_post', [$this->posts, 'onTrashed']);
                add_action('untrashed_post', [$this->posts, 'onUntrashed']);
                add_action('deleted_post', [$this->posts, 'onDeleted']);
            }
        }
        if ($cloudMode) {
            $this->cloudSync->register();
            $this->cloudPrivacy?->register();
        }
        if (null !== $this->tokens) {
            // Logged-in users only: WordPress answers an anonymous visitor's request itself (400, `0`).
            add_action('wp_ajax_' . TokenMintEndpoint::ACTION, [$this->tokens, 'handle']);
        }
        $this->api?->register();
        $this->adminApi?->register();
        $this->frontend?->register();
        $this->editor?->register();
        $this->commentCounts?->register();
        $this->commentsNumber?->register();
        $this->commentsColumn?->register();
        $this->privacy?->register();
        if (null !== $this->import) {
            add_action('admin_post_' . NativeImportAction::ACTION, [new NativeImportAction($this->import), 'handle']);
            // WP-CLI defines its class before it loads WordPress; elsewhere the command does not exist.
            if (class_exists(WP_CLI::class, false)) {
                WP_CLI::add_command(ImportCommand::NAME, self::importCommand($this->import));
            }
        }
        if (null !== $this->export) {
            // The package leaves the site only through this administrators' download (specs/migration-format.md).
            $export = $this->export;
            add_action(
                'admin_post_' . ExportDownload::ACTION,
                static function () use ($export): void {
                    (new ExportDownload($export()))->handle();
                }
            );
            add_action(
                ExportServices::EXPIRE_HOOK,
                static function () use ($export): void {
                    $export()->expire();
                }
            );
        }
        if (null !== $this->cloud && class_exists(WP_CLI::class, false)) {
            WP_CLI::add_command(ModeCommand::NAME, self::modeCommand($this->cloud, $this->export, $this->upload));
            if (null !== $this->cloudImport) {
                WP_CLI::add_command(
                    CloudImportCommand::NAME,
                    self::cloudImportCommand($this->cloudImport, $this->cloudFetch)
                );
            }
        }
        if (null !== $this->jobs) {
            // Before `init`, where the schedule check reads the job switches (docs/performance.md).
            add_action('plugins_loaded', [new OptionPrimer(), 'prime'], 0);
            add_filter('cron_schedules', [$this->jobs, 'addSchedule']);
            add_action('init', [$this->jobs, 'schedule']);
            add_action(JobScheduler::RUN_HOOK, [$this->jobs, 'runQueue']);
            add_action(JobScheduler::PURGE_HOOK, [$this->jobs, 'enqueuePurge']);
        }
        if (null !== $this->rateEvents) {
            add_action('init', [$this->rateEvents, 'schedule']);
            add_action(RateEventPrune::HOOK, [$this->rateEvents, 'run']);
        }
        $this->usage?->register();
        $this->siteHealth?->register();
    }

    /**
     * Activation: brings the current site's schema up to date, retrying a failed migration at once, creates the
     * client id (decision D72) and the token signing secret, schedules the job queue's cron events and the rate
     * events prune (decision D88), writes the extension switches (ExtensionRegistry::ensureSwitches()) and queues the
     * posts backfill (decision D73).
     *
     * On a network activation the other sites migrate on their next request, through migrateIfNeeded(), and create
     * their secret when the first token is minted.
     */
    public function activate(): void
    {
        $this->runMigrations();
        $this->clientId?->current();
        if (null !== $this->jwtSecret) {
            try {
                $this->jwtSecret->ensure();
            } catch (CryptoUnavailable | InvalidEncryptionKey) {
                // Activation goes on: the secret is created on first use, and minting reports the fault until then.
            }
        }
        $this->jobs?->schedule();
        $this->rateEvents?->schedule();
        $this->usage?->schedule();
        $this->extensions?->ensureSwitches();
        if (!$this->migrations->needsMigration()) {
            $this->backfill?->start();
        }
    }

    /**
     * Deactivation keeps all data, queued jobs included, and unschedules the plugin's cron events.
     */
    public function deactivate(): void
    {
        $this->jobs?->unschedule();
        if (null !== $this->rateEvents) {
            RateEventPrune::unschedule();
        }
        if (null !== $this->usage) {
            UsageHourly::unschedule();
        }
    }

    /**
     * The extensions that are on register their points for this request (`plugins_loaded`), with the cron callbacks
     * of their recurring jobs. Skipped while the plugin's own schema is behind: the extensions build on it. Reads
     * nothing once the switches option exists (the first request after an update that brought an extension writes
     * it, if activation did not).
     */
    public function bootExtensions(): void
    {
        if (null === $this->extensions || $this->migrations->needsMigration()) {
            return;
        }
        $this->extensions->ensureSwitches();
        $this->extensions->boot();
        $this->jobs?->hookRecurring();
    }

    /**
     * Runs pending migrations when the stored schema version is missing or behind (`plugins_loaded`), except
     * shortly after a failed run, then the upgrade routines of a new plugin version once the schema is current.
     */
    public function migrateIfNeeded(): void
    {
        if ($this->migrations->needsMigration()) {
            $retryAfter = $this->options->get(OptionNames::MIGRATION_RETRY_AFTER);
            if (is_numeric($retryAfter) && (int) $retryAfter > ($this->clock)()) {
                return;
            }
            $this->runMigrations();
        }
        if (!$this->migrations->needsMigration()) {
            $this->backfill?->afterUpgrade();
        }
    }

    /**
     * Runs the migrations, recording a failure for the admin notice instead of breaking the request. A run that
     * changed the schema queues the posts backfill: on a network activation this is how the other sites get theirs.
     * A site without a schema yet is new, and is marked as waiting for the setup wizard (SetupState).
     */
    private function runMigrations(): void
    {
        $before = $this->migrations->storedVersion();
        if (null === $before) {
            // A site that never had the schema is new: its administrators meet the setup wizard first. Sites set up
            // before the wizard existed have a schema version and are left as they are.
            (new SetupState($this->options))->markPending();
        }
        try {
            $after = $this->migrations->migrate();
            if (null !== $after) {
                $this->options->delete(OptionNames::MIGRATION_ERROR);
                $this->options->delete(OptionNames::MIGRATION_RETRY_AFTER);
                if ($after !== $before) {
                    $this->backfill?->start();
                }
            }
        } catch (MigrationFailed | DatabaseError $failure) {
            $this->options->set(OptionNames::MIGRATION_ERROR, $failure->getMessage(), false);
            // Autoloaded: it is read on every request while the schema is behind.
            $this->options->set(
                OptionNames::MIGRATION_RETRY_AFTER,
                ($this->clock)() + self::MIGRATION_RETRY_DELAY,
                true
            );
        }
    }
}
