<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public;

use Closure;
use Quelora\Comments\Api\Public\Comments\CommentLikersController;
use Quelora\Comments\Api\Public\Comments\CommentLikesController;
use Quelora\Comments\Api\Public\Comments\CommentReportsController;
use Quelora\Comments\Api\Public\Comments\NewCommentsController;
use Quelora\Comments\Api\Public\Comments\OptionalFeaturesController;
use Quelora\Comments\Api\Public\Comments\OwnCommentsController;
use Quelora\Comments\Api\Public\Comments\ReaderLanguage;
use Quelora\Comments\Api\Public\Comments\Suspensions;
use Quelora\Comments\Api\Public\Comments\ThreadModerationController;
use Quelora\Comments\Api\Public\Posts\CommentPresenter;
use Quelora\Comments\Api\Public\Posts\LikersController;
use Quelora\Comments\Api\Public\Posts\NestedController;
use Quelora\Comments\Api\Public\Posts\ReactionsController;
use Quelora\Comments\Api\Public\Posts\StatsController;
use Quelora\Comments\Api\Public\Posts\ThreadController;
use Quelora\Comments\Api\Public\Posts\ThreadPages;
use Quelora\Comments\Api\Public\Posts\ViewerMarks;
use Quelora\Comments\Api\Public\Profiles\ActivitiesController;
use Quelora\Comments\Api\Public\Profiles\ActivityItems;
use Quelora\Comments\Api\Public\Notifications\PushSubscriptionsController;
use Quelora\Comments\Api\Public\Profiles\BlocksController;
use Quelora\Comments\Api\Public\Profiles\BookmarksController;
use Quelora\Comments\Api\Public\Profiles\FollowsController;
use Quelora\Comments\Api\Public\Profiles\MemberReportsController;
use Quelora\Comments\Api\Public\Profiles\ProfileLists;
use Quelora\Comments\Api\Public\Profiles\ProfileMediaController;
use Quelora\Comments\Api\Public\Profiles\ProfilePresenter;
use Quelora\Comments\Api\Public\Profiles\ProfileReadsController;
use Quelora\Comments\Api\Public\Profiles\SocialLinksController;
use Quelora\Comments\Api\Public\Profiles\SocialLinksView;
use Quelora\Comments\Domain\Profiles\Social\SocialAccountStore;
use Quelora\Comments\Infrastructure\Settings\Site\ProfilesSettings;
use Quelora\Comments\Api\Public\Profiles\ProfileSearchController;
use Quelora\Comments\Api\Public\Profiles\ProfileSettingsController;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Domain\Comments\CommentPipeline;
use Quelora\Comments\Domain\Comments\Audio\CommentAudios;
use Quelora\Comments\Domain\Comments\CommentWrites;
use Quelora\Comments\Domain\Comments\HeldComments;
use Quelora\Comments\Domain\Comments\TextCleaner;
use Quelora\Comments\Domain\Follows\FollowingSwitch;
use Quelora\Comments\Domain\Follows\FollowRelations;
use Quelora\Comments\Domain\Follows\Follows;
use Quelora\Comments\Domain\Identity\WordPressAuthUrls;
use Quelora\Comments\Domain\Moderation\Akismet\AkismetSpamFilter;
use Quelora\Comments\Domain\Moderation\BannedWords;
use Quelora\Comments\Domain\Moderation\CommentModeration;
use Quelora\Comments\Domain\Moderation\DisallowedKeys;
use Quelora\Comments\Domain\Moderation\Llm\LlmProviders;
use Quelora\Comments\Domain\Moderation\Llm\SiteContentModerator;
use Quelora\Comments\Domain\Moderation\MemberBans;
use Quelora\Comments\Domain\Moderation\ThreadModerators;
use Quelora\Comments\Domain\Moderation\TokenUsage;
use Quelora\Comments\Domain\Moderation\Toxicity\SiteToxicityScorer;
use Quelora\Comments\Domain\Moderation\Toxicity\ToxicityProviders;
use Quelora\Comments\Domain\Notifications\CommentActivities;
use Quelora\Comments\Domain\Notifications\Email\NotificationEmails;
use Quelora\Comments\Domain\Notifications\FollowActivities;
use Quelora\Comments\Domain\Notifications\Push\PushNotifications;
use Quelora\Comments\Domain\Notifications\Recipients;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Domain\Posts\EntityLookup;
use Quelora\Comments\Domain\Posts\PostProvisioner;
use Quelora\Comments\Domain\Posts\PostTargets;
use Quelora\Comments\Domain\Posts\WordPressPosts;
use Quelora\Comments\Domain\Profiles\Actors;
use Quelora\Comments\Domain\Profiles\ImageStore;
use Quelora\Comments\Domain\Profiles\InterfaceLanguage;
use Quelora\Comments\Domain\Profiles\MemberBlocks;
use Quelora\Comments\Domain\Profiles\PicturePolicy;
use Quelora\Comments\Domain\Profiles\ProfileDirectory;
use Quelora\Comments\Domain\Profiles\ProfileEdits;
use Quelora\Comments\Domain\Profiles\ProfileMedia;
use Quelora\Comments\Domain\Profiles\ProfileProvisioner;
use Quelora\Comments\Domain\Profiles\UniqueNameGenerator;
use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Domain\Profiles\WordPressUsers;
use Quelora\Comments\Domain\Reactions\CommentLikes;
use Quelora\Comments\Domain\Reactions\PostReactions;
use Quelora\Comments\Domain\Reports\CommentReports;
use Quelora\Comments\Domain\Reports\MemberReports;
use Quelora\Comments\Extensions\Events\DomainEvents;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Extensions\ProfileDecorations;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Cache\ObjectCache;
use Quelora\Comments\Infrastructure\Cache\WordPressTransients;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Blocks\BlockRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Bookmarks\BookmarkRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\ThreadQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Audio\AudioRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\TranslationRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Counters;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Push\PushSubscriptionRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Shares\ShareRepository;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Remote\WordPressRemoteHttp;
use Quelora\Comments\Infrastructure\Usage\ExternalSpend;
use Quelora\Comments\Infrastructure\Usage\MeteredAiClient;
use Quelora\Comments\Infrastructure\Usage\MeteredRemoteHttp;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Logging\ServerLog;
use Quelora\Comments\Infrastructure\Settings\OptionStore;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\Site\ToxicitySecrets;
use Quelora\Comments\Integrations\AiClient\WordPressAiClient;
use Quelora\Comments\Integrations\Giphy\GifSearch;
use Quelora\Comments\Integrations\Giphy\GifSwitch;
use Quelora\Comments\Integrations\Translation\CommentTranslator;
use Quelora\Comments\Integrations\Translation\SiteLanguageDetector;
use Quelora\Comments\Integrations\Translation\TranslationProviders;
use Quelora\Comments\Integrations\WebPush\PushEndpoint;
use Quelora\Comments\Integrations\WebPush\PushKeys;
use WP_Post;
use WP_User;
use wpdb;

/**
 * Builds the controllers of the public API (`src/Api/Public/`) from the services of one request. Plugin adds them
 * to the API; the integration tests build the same controllers on a test clock, cache and transaction, so what they
 * cover is what the plugin serves.
 */
final class PublicRoutes
{
    /**
     * @param wpdb              $db           WordPress database access.
     * @param TableRegistry     $tables       Table names of the current site.
     * @param OptionStore       $options      The site's options.
     * @param Clock             $clock        Time source.
     * @param ObjectCache       $cache        The object cache behind the versioned cache.
     * @param Transaction       $transaction  Transaction around each write and its counters.
     * @param ObjectIdGenerator $ids          `_id` source.
     * @param JobQueue          $jobs         The job queue, for the notification e-mails.
     * @param string            $version      The plugin version.
     * @param string            $uploadAction The action WordPress's upload handling runs (see ImageStore); the
     *                                         tests pass `wp_handle_mock_upload`.
     * @param ExtensionPoints|null $extensions What the enabled extensions registered (domain events, `/config`
     *                                         filters, profile decorators, comment pipeline filters); null for none.
     *                                         Their own controllers are added by Plugin.
     */
    public function __construct(
        private wpdb $db,
        private TableRegistry $tables,
        private OptionStore $options,
        private Clock $clock,
        private ObjectCache $cache,
        private Transaction $transaction,
        private ObjectIdGenerator $ids,
        private JobQueue $jobs,
        private string $version,
        private string $uploadAction = 'wp_handle_upload',
        private ?ExtensionPoints $extensions = null
    ) {
    }

    /**
     * Every public controller.
     *
     * @return list<Controller>
     */
    public function controllers(): array
    {
        $counters = new Counters($this->db, $this->tables);
        $posts = new PostRepository($this->db, $this->tables, $counters, $this->clock);
        $comments = new CommentRepository($this->db, $this->tables, $counters, $this->transaction, $this->clock);
        $profiles = new ProfileRepository($this->db, $this->tables, $this->clock);
        $likes = new LikeRepository($this->db, $this->tables, $counters, $this->transaction, $this->clock, $this->ids);
        $bookmarks = new BookmarkRepository(
            $this->db,
            $this->tables,
            $counters,
            $this->transaction,
            $this->clock,
            $this->ids
        );
        $cache = new CacheService($this->cache);
        $events = $this->events($profiles);
        $decorations = null === $this->extensions ? null : new ProfileDecorations($this->extensions);
        $marks = new ViewerMarks(new UserProfiles($profiles), $likes, $bookmarks);
        $moderators = $this->threadModerators($profiles);
        $pages = new ThreadPages(
            new ThreadQuery($this->db, $this->tables),
            new CommentPresenter(
                $profiles,
                static fn (): string => __('This comment was removed.', 'quelora-comments')
            ),
            $cache,
            $this->clock
        );
        $targets = $this->targets($posts);
        $activities = new ActivityRepository($this->db, $this->tables, $this->clock);
        $shares = new ShareRepository(
            $this->db,
            $this->tables,
            $counters,
            $this->transaction,
            $this->clock,
            $this->ids
        );
        $follows = new FollowRepository(
            $this->db,
            $this->tables,
            $counters,
            $this->transaction,
            $this->clock,
            $this->ids
        );
        $relations = new FollowRelations(
            $follows,
            new FollowingSwitch(new SiteSettingsStore($this->options, new SecretCipher(new WordPressKeySource())))
        );

        return array_merge(
            [
                new HealthController($this->clock),
                new ConfigController(new WidgetConfig(
                    new SiteSettingsStore($this->options, new SecretCipher(new WordPressKeySource())),
                    new SitePostConfigStore($this->options),
                    new WordPressAuthUrls(),
                    $this->version,
                    $this->extensions,
                    new PushKeys($this->options, new SecretCipher(new WordPressKeySource()))
                )),
                $this->giphy(),
                new ReactionsController($targets, $this->actors($profiles), new PostReactions(
                    $likes,
                    $shares,
                    $activities,
                    $cache,
                    $this->ids,
                    $this->clock,
                    $events
                )),
                new ThreadController($posts, $comments, $pages, $marks, $decorations, $moderators),
                new StatsController(
                    $posts,
                    $targets,
                    $marks,
                    $this->translationReady(),
                    new SitePostConfigStore($this->options)
                ),
                new LikersController($posts, $likes, $profiles, $marks, $cache, $this->clock, $relations),
                new NestedController($comments, $posts, $pages, $marks, $decorations, $moderators),
            ],
            $this->commentControllers(
                $posts,
                $comments,
                $profiles,
                $likes,
                $activities,
                $marks,
                $cache,
                $counters,
                $relations,
                [$events, $decorations, $moderators]
            ),
            $this->profileControllers(
                $posts,
                $comments,
                $profiles,
                [$likes, $shares, $bookmarks],
                $activities,
                $cache,
                $counters,
                [$follows, $relations],
                [$events, $decorations]
            )
        );
    }

    /**
     * The domain events of the writes, on this transaction, when extensions are wired in.
     */
    private function events(ProfileRepository $profiles): ?DomainEvents
    {
        if (null === $this->extensions) {
            return null;
        }

        return DomainEvents::withProfiles($this->extensions, $this->transaction, $this->ids, $this->clock, $profiles);
    }

    /**
     * The controllers of `/comments` (specs/public-api.md §5).
     *
     * @param array{DomainEvents|null, ProfileDecorations|null, ThreadModerators} $extensions The extensions' events
     *                                         and decorations, and who may moderate from the thread.
     * @return list<Controller>
     */
    private function commentControllers(
        PostRepository $posts,
        CommentRepository $comments,
        ProfileRepository $profiles,
        LikeRepository $likes,
        ActivityRepository $activities,
        ViewerMarks $marks,
        CacheService $cache,
        Counters $counters,
        FollowRelations $relations,
        array $extensions
    ): array {
        [$events, $decorations, $moderators] = $extensions;
        $targets = $this->targets($posts);
        $actors = $this->actors($profiles);
        $suspensions = new Suspensions(new UserProfiles($profiles));
        $blocks = new BlockRepository(
            $this->db,
            $this->tables,
            $counters,
            $this->transaction,
            $this->clock,
            $this->ids
        );
        $users = new WordPressUsers();
        $notifications = $this->notifications($profiles, $activities, $blocks);
        $authorName = $this->authorName($profiles, $users);
        $cleaner = new TextCleaner(static fn (string $text): string => wp_strip_all_tags($text));
        $translations = new TranslationRepository($this->db, $this->tables, $this->ids, $this->clock);
        $pipeline = new CommentPipeline(
            $targets,
            $cleaner,
            new BannedWords(static fn (string $text): string => remove_accents($text)),
            $this->disallowedKeys($authorName),
            $this->spamFilter($authorName),
            $this->toxicityScorer(),
            $this->contentModerator(),
            $this->languageDetector(),
            // Decision D13: comments carry the site's language unless it is detected (decision D83).
            static fn (): string => substr(get_locale(), 0, 2),
            $this->gifsOffered(),
            $this->extensions
        );
        $audios = $this->commentAudios($comments);
        $writes = new CommentWrites(
            $comments,
            $notifications,
            $translations,
            $this->transaction,
            $cache,
            $this->ids,
            $this->clock,
            $events,
            $audios
        );
        $postDefaults = new SitePostConfigStore($this->options);
        $likers = new CommentLikersController(
            $comments,
            $posts,
            $likes,
            $profiles,
            $marks,
            $cache,
            $this->clock,
            $relations
        );
        $reports = new ReportRepository($this->db, $this->tables, $this->transaction, $this->clock, $this->ids);

        return [
            new NewCommentsController(
                $suspensions,
                $pipeline,
                $comments,
                $actors,
                $writes,
                $decorations,
                $postDefaults
            ),
            new OwnCommentsController(
                $suspensions,
                $pipeline,
                $comments,
                $posts,
                $profiles,
                $targets,
                $writes,
                $this->clock,
                $decorations
            ),
            new CommentLikesController(
                $suspensions,
                $targets,
                $comments,
                $actors,
                new CommentLikes($likes, $notifications, $this->transaction, $cache, $events),
                $marks,
                $likes,
                $likers
            ),
            $likers,
            new CommentReportsController(
                $suspensions,
                $comments,
                $profiles,
                $reports,
                $actors,
                new CommentReports($reports, $blocks, $this->transaction, $cache)
            ),
            new ThreadModerationController(
                $moderators,
                $comments,
                $posts,
                $profiles,
                new CommentModeration(
                    $comments,
                    $cache,
                    $events,
                    new HeldComments($posts, $profiles, $comments, $writes),
                    $audios
                ),
                new MemberBans($profiles, $cache),
                new SocialAccountStore()
            ),
            new OptionalFeaturesController(
                $comments,
                $posts,
                $this->commentTranslator($translations, $cleaner),
                new ReaderLanguage(
                    new UserProfiles($profiles),
                    static fn (): string => InterfaceLanguage::forLocale(get_locale())
                ),
                new AudioRepository($this->db, $this->tables, $this->ids, $this->clock),
                $moderators
            ),
        ];
    }

    /**
     * The publication of held comments for another caller's moderation (the admin routes, plan
     * specs/audio-comments.md §6.2): the writes and notifications of the public API, on this object's transaction,
     * which must be the one the caller's repositories use.
     */
    public function heldComments(
        PostRepository $posts,
        CommentRepository $comments,
        ProfileRepository $profiles,
        CacheService $cache,
        ?DomainEvents $events
    ): HeldComments {
        $counters = new Counters($this->db, $this->tables);
        $blocks = new BlockRepository(
            $this->db,
            $this->tables,
            $counters,
            $this->transaction,
            $this->clock,
            $this->ids
        );
        $writes = new CommentWrites(
            $comments,
            $this->notifications($profiles, new ActivityRepository($this->db, $this->tables, $this->clock), $blocks),
            new TranslationRepository($this->db, $this->tables, $this->ids, $this->clock),
            $this->transaction,
            $cache,
            $this->ids,
            $this->clock,
            $events,
            $this->commentAudios($comments)
        );

        return new HeldComments($posts, $profiles, $comments, $writes);
    }

    /**
     * The recordings of audio comments with their comments' `hasAudio` (plan specs/audio-comments.md §9).
     */
    public function commentAudios(CommentRepository $comments): CommentAudios
    {
        return new CommentAudios(new AudioRepository($this->db, $this->tables, $this->ids, $this->clock), $comments);
    }

    /**
     * The activity rows, e-mails and push of comments, replies and comment likes.
     */
    private function notifications(
        ProfileRepository $profiles,
        ActivityRepository $activities,
        BlockRepository $blocks
    ): CommentActivities {
        $users = new WordPressUsers();

        return new CommentActivities(
            $activities,
            new Recipients(
                $profiles,
                $blocks,
                new WordPressPosts(),
                $users,
                new UserProfiles($profiles),
                $this->provisioner($profiles, $users)
            ),
            new NotificationEmails($this->jobs, $this->cloudSendsEmails()),
            $this->ids,
            $this->clock,
            $this->pushNotifications()
        );
    }

    /**
     * Comment translation with the site's saved `translation` module and the real providers (decision D83). The
     * settings are read when a comment is translated, not when the routes are built.
     */
    private function commentTranslator(TranslationRepository $translations, TextCleaner $cleaner): CommentTranslator
    {
        $store = new SiteSettingsStore($this->options, new SecretCipher(new WordPressKeySource()));

        return new CommentTranslator(
            static fn () => $store->load()->translation(),
            TranslationProviders::translators(
                new WordPressRemoteHttp(),
                apply_filters(
                    TranslationProviders::TRANSLATION_TIMEOUT_FILTER,
                    TranslationProviders::TRANSLATION_TIMEOUT
                )
            ),
            $translations,
            $cleaner,
            // The server's error log: the line names the provider's failure, no text, author or key.
            ServerLog::writer()
        );
    }

    /**
     * Language detection of new comments and edits with the site's saved `language` module (decision D83), read when
     * a comment is checked.
     */
    private function languageDetector(): SiteLanguageDetector
    {
        $store = new SiteSettingsStore($this->options, new SecretCipher(new WordPressKeySource()));

        return new SiteLanguageDetector(
            static fn () => $store->load()->language(),
            TranslationProviders::detectors(
                new WordPressRemoteHttp(),
                apply_filters(TranslationProviders::DETECTION_TIMEOUT_FILTER, TranslationProviders::DETECTION_TIMEOUT)
            ),
            // The server's error log: the line names the provider's failure, no text, author or key.
            ServerLog::writer()
        );
    }

    /**
     * Whether comments can be translated, from the site's saved `translation` module; the key is never read out.
     *
     * @return Closure(): bool
     */
    private function translationReady(): Closure
    {
        $store = new SiteSettingsStore($this->options, new SecretCipher(new WordPressKeySource()));

        return static fn (): bool => TranslationProviders::translationReady($store->load()->translation());
    }

    /**
     * The name of a writer as their comments show it: first and last name from the profile, else its handle; before
     * their first comment, from the WordPress account the profile will be created from.
     *
     * @return Closure(int): string
     */
    private function authorName(ProfileRepository $profiles, WordPressUsers $users): Closure
    {
        $known = new UserProfiles($profiles);

        return static function (int $userId) use ($known, $users): string {
            $profile = $known->find($userId);
            if (null !== $profile) {
                $name = trim(($profile->givenName ?? '') . ' ' . ($profile->familyName ?? ''));

                return '' === $name ? $profile->name : $name;
            }
            $identity = $users->identity($userId);

            return null === $identity ? '' : trim($identity->givenName . ' ' . $identity->familyName);
        };
    }

    /**
     * WordPress's Disallowed Comment Keys (decision D82), checked by WordPress's own function with what WordPress
     * checks for a logged-in commenter: the name, the account's e-mail address, the text, the client's address and
     * user agent. Moderators and the post's author skip the list, as in `wp_check_comment_data()`.
     *
     * @param Closure(int): string $authorName
     */
    private function disallowedKeys(Closure $authorName): DisallowedKeys
    {
        return new DisallowedKeys(
            $authorName,
            static function (int $userId): string {
                $user = get_userdata($userId);

                return $user instanceof WP_User ? $user->user_email : '';
            },
            static function (int $userId, ?int $wpPostId): bool {
                if (user_can($userId, 'moderate_comments')) {
                    return true;
                }
                $post = null === $wpPostId ? null : get_post($wpPostId);

                return $post instanceof WP_Post && (int) $post->post_author === $userId;
            },
            static fn (
                string $author,
                string $email,
                string $url,
                string $text,
                string $ip,
                string $userAgent
            ): bool => wp_check_comment_disallowed_list($author, $email, $url, $text, $ip, $userAgent)
        );
    }

    /**
     * Akismet's check of new comments and replies when the site runs the Akismet plugin with a key, the author named
     * as their comments show them.
     *
     * @param Closure(int): string $authorName
     */
    private function spamFilter(Closure $authorName): AkismetSpamFilter
    {
        return new AkismetSpamFilter(
            'Akismet',
            $authorName,
            static fn (): array => [
                'blog' => (string) get_option('home'),
                'blog_lang' => get_locale(),
                'blog_charset' => (string) get_option('blog_charset'),
            ],
            // Akismet's own test mode switch, which its native checks honor the same way.
            static fn (): bool => defined('AKISMET_TEST_MODE') && (bool) constant('AKISMET_TEST_MODE'),
            // The server's error log: the line names the failure, no text, author or key.
            ServerLog::writer()
        );
    }

    /**
     * The toxicity check of new comments and edits with the site's saved settings and the real providers (decision
     * D25). The settings are read when a comment is checked, not when the routes are built.
     */
    private function toxicityScorer(): SiteToxicityScorer
    {
        $store = new SiteSettingsStore($this->options, new SecretCipher(new WordPressKeySource()));

        return new SiteToxicityScorer(
            ToxicityProviders::analysis(
                new MeteredRemoteHttp(new WordPressRemoteHttp(), ExternalSpend::MODERATION),
                apply_filters(ToxicityProviders::TIMEOUT_FILTER, ToxicityProviders::DEFAULT_TIMEOUT)
            ),
            static fn (): array => ToxicitySecrets::saved($store->load()),
            // The server's error log: the line names the provider's failure, no text, author or key.
            ServerLog::writer()
        );
    }

    /**
     * The language model check of new comments and edits with the site's saved settings, asked through WordPress's
     * AI Client (decisions D23, D24), whose tokens are counted per day. The settings are read when a comment is
     * checked.
     */
    private function contentModerator(): SiteContentModerator
    {
        $store = new SiteSettingsStore($this->options, new SecretCipher(new WordPressKeySource()));

        return new SiteContentModerator(
            LlmProviders::analysis(
                new MeteredAiClient(new WordPressAiClient(), ExternalSpend::MODERATION),
                new TokenUsage($this->options, $this->clock)
            ),
            static fn (): array => $store->load()->module('moderation'),
            // The server's error log: the line names the provider's failure, no text or author.
            ServerLog::writer()
        );
    }

    /**
     * Whether the site offers GIFs, as `/config` tells the widget (`comments.allowGif`): the GIF switch is on and a
     * Giphy key is stored. Read when a comment is checked.
     *
     * @return \Closure(): bool
     */
    private function gifsOffered(): \Closure
    {
        $store = new SiteSettingsStore($this->options, new SecretCipher(new WordPressKeySource()));
        $postDefaults = new SitePostConfigStore($this->options);

        return static fn (): bool => GifSwitch::ready($postDefaults->current(), $store->load()->giphy());
    }

    /**
     * The GIF picker's proxy to Giphy with the site's saved key (decision D35), behind the administrator's GIF switch.
     * The settings are read when a page is asked, not when the routes are built.
     */
    private function giphy(): GiphyController
    {
        $store = new SiteSettingsStore($this->options, new SecretCipher(new WordPressKeySource()));
        $postDefaults = new SitePostConfigStore($this->options);

        return new GiphyController(
            new GifSearch(
                static fn () => $store->load()->giphy(),
                new MeteredRemoteHttp(new WordPressRemoteHttp(), ExternalSpend::GIPHY),
                apply_filters(GifSearch::TIMEOUT_FILTER, GifSearch::DEFAULT_TIMEOUT),
                new WordPressTransients(),
                // The server's error log: the line names Giphy's failure, no key, URL or search text.
                ServerLog::writer(),
                $this->cache->isPersistent()
            ),
            static fn (): bool => GifSwitch::on($postDefaults->current()),
            $this->extensions
        );
    }

    /**
     * The controllers of `/profile` (specs/public-api.md §6), the follow routes included (decision D89).
     *
     * @param array{LikeRepository, ShareRepository, BookmarkRepository} $reactions A profile's likes, shares and
     *                                                                            bookmarks.
     * @param array{FollowRepository, FollowRelations}                    $following Follows and the viewer's flags.
     * @param array{DomainEvents|null, ProfileDecorations|null}          $extensions The extensions' events and
     *                                                                               decorations.
     * @return list<Controller>
     */
    private function profileControllers(
        PostRepository $posts,
        CommentRepository $comments,
        ProfileRepository $profiles,
        array $reactions,
        ActivityRepository $activities,
        CacheService $cache,
        Counters $counters,
        array $following,
        array $extensions
    ): array {
        [$events, $decorations] = $extensions;
        $actors = $this->actors($profiles);
        $viewers = new UserProfiles($profiles);
        $suspensions = new Suspensions($viewers);
        $directory = new ProfileDirectory($profiles);
        $blocks = new BlockRepository(
            $this->db,
            $this->tables,
            $counters,
            $this->transaction,
            $this->clock,
            $this->ids
        );
        $reports = new ReportRepository($this->db, $this->tables, $this->transaction, $this->clock, $this->ids);
        [$likes, $shares, $bookmarks] = $reactions;
        [$follows, $relations] = $following;
        $items = new ActivityItems($posts, $comments, $profiles);
        $lists = new ProfileLists($comments, $likes, $shares, $bookmarks, $items, $cache, $follows);
        $presenter = new ProfilePresenter($lists, $items, $blocks, $relations, $decorations);
        $images = new ImageStore($this->clock, $this->uploadAction);
        $socialSettings = $this->profilesSettings();
        $socialStore = new SocialAccountStore();
        $social = new SocialLinksView($socialSettings, $socialStore, $relations, $blocks, $decorations);

        return [
            new ProfileReadsController($actors, $viewers, $directory, $presenter, $social),
            new SocialLinksController(
                $suspensions,
                $actors,
                $socialSettings,
                $socialStore,
                $social,
                static fn (string $url): bool => false !== wp_http_validate_url($url)
            ),
            new ProfileSearchController($viewers, $directory, $lists, $items, $blocks, $profiles, $follows, $relations),
            new ActivitiesController($viewers, $activities, $relations),
            new FollowsController(
                $suspensions,
                $actors,
                $viewers,
                $directory,
                new Follows(
                    $follows,
                    $blocks,
                    new FollowActivities(
                        $activities,
                        new NotificationEmails($this->jobs, $this->cloudSendsEmails()),
                        $this->ids,
                        $this->clock,
                        $this->pushNotifications()
                    ),
                    $this->transaction,
                    $cache
                ),
                $relations,
                $follows
            ),
            new ProfileSettingsController(
                $suspensions,
                $actors,
                $profiles,
                new ProfileEdits(
                    $profiles,
                    new WordPressUsers(),
                    $cache,
                    static fn (string $name): string => sanitize_text_field($name)
                ),
                $presenter,
                $cache
            ),
            new ProfileMediaController(
                $suspensions,
                $actors,
                $images,
                new ProfileMedia($profiles, $images, $cache),
                $presenter
            ),
            new BookmarksController($this->targets($posts), $actors, $bookmarks, $cache, $events),
            new BlocksController(
                $actors,
                $viewers,
                $directory,
                new MemberBlocks($blocks, $follows, $this->transaction, $cache)
            ),
            new MemberReportsController(
                $suspensions,
                $actors,
                $directory,
                $reports,
                new MemberReports($reports, $blocks, $this->transaction, $cache)
            ),
            new PushSubscriptionsController(
                $actors,
                $viewers,
                $this->pushSubscriptions(),
                PushEndpoint::forSite(self::siteHost()),
                $this->pushEnabled()
            ),
        ];
    }

    /**
     * The posts writes act on, created from WordPress during the backfill (decision D73), and their rules.
     */
    private function targets(PostRepository $posts): PostTargets
    {
        return new PostTargets(
            new PostProvisioner(
                $posts,
                new WordPressPosts(),
                new EntityLookup($this->db),
                EnabledPostTypes::ofSite($this->options),
                $this->ids,
                $this->clock
            ),
            new SitePostConfigStore($this->options)
        );
    }

    /**
     * The profiles of authenticated writers, created on their first interaction.
     */
    private function actors(ProfileRepository $profiles): Actors
    {
        $users = new WordPressUsers();

        return new Actors($users, $this->provisioner($profiles, $users));
    }

    /**
     * Creates and refreshes profiles from WordPress accounts.
     */
    private function provisioner(ProfileRepository $profiles, WordPressUsers $users): ProfileProvisioner
    {
        return new ProfileProvisioner(
            $profiles,
            new UserProfiles($profiles),
            new UniqueNameGenerator(
                static fn (string $name): bool => $profiles->nameExists($name),
                static fn (int $min, int $max): int => random_int($min, $max),
                $this->clock
            ),
            new PicturePolicy(static fn (): string => $users->uploadsBaseUrl()),
            $this->ids,
            $this->clock,
            // Decision D74: new members see the widget in the site's language when it ships one.
            static fn (): string => InterfaceLanguage::forLocale(get_locale())
        );
    }

    /**
     * The `profiles` module (members' social accounts, decision D145), read when a request asks.
     *
     * @return Closure(): ProfilesSettings
     */
    private function profilesSettings(): Closure
    {
        $store = new SiteSettingsStore($this->options, new SecretCipher(new WordPressKeySource()));

        return static fn (): ProfilesSettings => $store->load()->profiles();
    }

    /**
     * Who may moderate from the thread (specs/frontend-moderation.md §2, §3): in local mode, while the site's switch
     * is on (always without AI moderation, else the administrator's setting), users with `moderate_comments` whose
     * profile is not banned. The settings are read when a request asks, not when the routes are built.
     */
    private function threadModerators(ProfileRepository $profiles): ThreadModerators
    {
        $store = new SiteSettingsStore($this->options, new SecretCipher(new WordPressKeySource()));
        $mode = new CloudMode($this->options);

        return new ThreadModerators(
            static fn (): bool => CloudMode::CLOUD !== $mode->current()
                && $store->load()->moderation()->threadModerationOn(WordPressAiClient::present()),
            new UserProfiles($profiles),
            static fn (int $userId): bool => user_can($userId, AdminCapability::CONTENT)
        );
    }

    /**
     * Queues Web Push notifications while push is on (decision D141).
     */
    private function pushNotifications(): PushNotifications
    {
        return new PushNotifications($this->jobs, $this->pushSubscriptions(), $this->pushEnabled());
    }

    /**
     * The members' push subscriptions.
     */
    private function pushSubscriptions(): PushSubscriptionRepository
    {
        return new PushSubscriptionRepository($this->db, $this->tables, $this->clock, $this->ids);
    }

    /**
     * Whether the site sends Web Push: the administrator turned it on and the site is not in cloud mode, where Quelora
     * Cloud sends push (decision D141).
     *
     * @return Closure(): bool
     */
    private function pushEnabled(): Closure
    {
        $mode = new CloudMode($this->options);
        $keys = new PushKeys($this->options, new SecretCipher(new WordPressKeySource()));

        return static fn (): bool => CloudMode::CLOUD !== $mode->current() && $keys->enabled();
    }

    /**
     * The site's host, which is never a push service.
     */
    private static function siteHost(): ?string
    {
        $host = wp_parse_url(home_url(), PHP_URL_HOST);

        return is_string($host) && '' !== $host ? $host : null;
    }

    /**
     * Whether Quelora Cloud sends the notification e-mails: the site is in cloud mode (decision D106).
     *
     * @return Closure(): bool
     */
    private function cloudSendsEmails(): Closure
    {
        $mode = new CloudMode($this->options);

        return static fn (): bool => CloudMode::CLOUD === $mode->current();
    }
}
