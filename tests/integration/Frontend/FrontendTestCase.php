<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Frontend;

use Closure;
use Quelora\Comments\Api\Public\Posts\CommentPresenter;
use Quelora\Comments\Api\Public\Posts\ThreadPages;
use Quelora\Comments\Api\Public\WidgetConfig;
use Quelora\Comments\Domain\Identity\WordPressAuthUrls;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Frontend\ActivePage;
use Quelora\Comments\Frontend\AnchorPlacement;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Frontend\PageConfig;
use Quelora\Comments\Frontend\RecentComments;
use Quelora\Comments\Frontend\WidgetAssets;
use Quelora\Comments\Frontend\WidgetLoader;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Cache\WordPressObjectCache;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\ThreadQuery;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository\RepositoryTestCase;

/**
 * Builds the front end the way Plugin does, with fresh state per test (the plugin's own instance remembers which
 * anchors it printed), and renders what it adds to a post's page.
 */
abstract class FrontendTestCase extends RepositoryTestCase
{
    protected const VERSION = '9.9.9-test';

    protected ActivePage $page;

    protected AnchorPlacement $anchors;

    protected PageConfig $config;

    protected WidgetLoader $loader;

    /**
     * The versioned cache of the latest comments list that build() uses; a new one over WordPress's object cache when
     * null.
     */
    protected ?CacheService $pageCache = null;

    /**
     * What extensions a test registered (specs/gamification.md §11.1); null for a site with none enabled.
     */
    protected ?ExtensionPoints $extensions = null;

    public function set_up(): void
    {
        parent::set_up();
        $this->build();
    }

    public function tear_down(): void
    {
        wp_reset_postdata();
        parent::tear_down();
    }

    /**
     * (Re)builds the services.
     *
     * @param (Closure(): bool)|null $legacyPluginActive Whether the original plugin counts as active.
     */
    protected function build(?Closure $legacyPluginActive = null): void
    {
        $options = new WordPressOptionStore();
        $this->page = new ActivePage(EnabledPostTypes::ofSite($options), $this->posts(), $legacyPluginActive);
        $settings = new SiteSettingsStore($options, new SecretCipher(new WordPressKeySource()));
        $this->anchors = new AnchorPlacement(
            $this->page,
            '/path/to/comments.php',
            $this->recentComments(null, $this->pageCache),
            static fn (): bool => $settings->load()->thread()->inlineDesktop()
        );
        $this->config = $this->pageConfig(new WidgetAssets(QUELORA_COMMENTS_FILE, self::VERSION));
        $this->loader = new WidgetLoader(
            $this->page,
            $this->config,
            $this->anchors,
            QUELORA_COMMENTS_FILE,
            self::VERSION
        );
    }

    /**
     * The page configuration as Plugin builds it, over the given build.
     */
    protected function pageConfig(WidgetAssets $assets): PageConfig
    {
        $options = new WordPressOptionStore();

        return new PageConfig(
            new ClientId($options),
            new WidgetConfig(
                new SiteSettingsStore($options, new SecretCipher(new WordPressKeySource())),
                new SitePostConfigStore($options),
                new WordPressAuthUrls(),
                self::VERSION,
                $this->extensions
            ),
            $assets,
            null,
            $this->extensions
        );
    }

    /**
     * Saves where the thread shows (decision D146): `drawer` or `inline_desktop`, and the comments box's maximum height
     * in the page when given (else its default).
     */
    protected function setThreadDisplay(string $display, ?int $inlineMaxHeight = null): void
    {
        $thread = ['display' => $display];
        if (null !== $inlineMaxHeight) {
            $thread['inlineMaxHeight'] = $inlineMaxHeight;
        }
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))
            ->save(['thread' => $thread]);
    }

    /**
     * The asset version the plugin's own build gives: the test's plugin version and the first seven characters of
     * the commit `widget/BUILD-INFO.txt` records.
     */
    protected static function assetVersion(): string
    {
        $info = (string) file_get_contents(QUELORA_COMMENTS_DIR . 'widget/BUILD-INFO.txt');
        preg_match('/^commit: ([0-9a-f]{40})$/m', $info, $match);

        return self::VERSION . '-' . substr($match[1] ?? '', 0, 7);
    }

    /**
     * The latest comments list, built as Plugin builds it.
     *
     * @param (Closure(): mixed)|null $count The number of comments to list; the filtered default otherwise.
     * @param CacheService|null       $cache The versioned cache; a new one over WordPress's object cache otherwise.
     */
    protected function recentComments(?Closure $count = null, ?CacheService $cache = null): RecentComments
    {
        $options = new WordPressOptionStore();

        return new RecentComments(
            $this->posts(),
            new ThreadPages(
                new ThreadQuery($this->db(), $this->tables),
                new CommentPresenter($this->profiles(), static fn (): string => 'This comment was removed.'),
                $cache ?? new CacheService(new WordPressObjectCache()),
                $this->clock
            ),
            new SitePostConfigStore($options),
            $count
        );
    }

    /**
     * A published post with open comments, unless the arguments say otherwise.
     *
     * @param array<string, mixed> $args wp_insert_post() arguments.
     */
    protected function publishedPost(array $args = []): int
    {
        return self::factory()->post->create(
            array_merge(['post_status' => 'publish', 'comment_status' => 'open'], $args)
        );
    }

    /**
     * Opens the post's page as WordPress does for a visitor and enters the loop.
     */
    protected function visit(int $postId): void
    {
        $this->go_to((string) get_permalink($postId));
        if (have_posts()) {
            the_post();
        }
    }

    /**
     * What the plugin adds to the page of a post: the content with its anchor, the comments area and the footer.
     */
    protected function render(int $postId): string
    {
        $this->build();
        $this->visit($postId);
        ob_start();
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output captured by the test.
        echo $this->anchors->onContent('<p>Post body.</p>');
        $this->anchors->renderCommentsArea();
        $body = (string) ob_get_clean();

        return $body . $this->footer();
    }

    /**
     * What the footer gets: the loader and its configuration as WordPress prints the footer scripts, or ''.
     */
    protected function footer(): string
    {
        $scripts = wp_scripts();
        $scripts->done = array_values(array_diff($scripts->done, [WidgetLoader::HANDLE]));
        wp_dequeue_script(WidgetLoader::HANDLE);
        wp_deregister_script(WidgetLoader::HANDLE);
        $this->loader->onFooter();
        if (!wp_script_is(WidgetLoader::HANDLE)) {
            return '';
        }
        ob_start();
        $scripts->do_items([WidgetLoader::HANDLE]);

        return (string) ob_get_clean();
    }
}
