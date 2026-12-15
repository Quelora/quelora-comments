<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Blocks;

use Closure;
use InvalidArgumentException;
use Quelora\Comments\Admin\App\BuildAsset;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Stats\BlockListsQuery;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Settings\Post\EffectivePostConfig;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use WP_Block_Supports;
use WP_Block_Type_Registry;

/**
 * The plugin's WordPress blocks (task 11.2, decision D144 point 2, specs/blocks.md): Recent comments, Most commented
 * posts and Top commenters. Dynamic blocks: each page view renders them on the server from the site's own tables, so
 * they work in posts, templates and the block widget areas, with or without the widget on the page.
 *
 * - **Same for everyone.** The output depends on the attributes and the language only, never on the visitor
 *   (decision D3), so pages stay cacheable and a member's own state never leaks into another's page.
 * - **Cached.** The list of a block is kept in the object cache (decision D70) under its attributes and language,
 *   with the `blocks` version tag (CacheService::blocks()) that comment writes, moderation, bans, erasure, members'
 *   names, pictures and privacy, and posts published, unpublished or trashed bump, and a five-minute lifetime for the
 *   changes no write announces (a date format, an avatar setting). Without a persistent object cache it is memoised
 *   for the request only, as every read of the plugin: each block then costs one statement on the plugin's tables.
 * - **Cloud mode.** The comments live in Quelora Cloud and the local tables are frozen (decision D96); no cloud route
 *   gives these lists without counting views, and a page view never calls the cloud (D110). So the blocks render
 *   nothing for visitors, and a notice in the editor (specs/blocks.md §7).
 *
 * Every value is escaped where it is printed. Links to a comment use the widget's deep link
 * (`#QUELORA-Q-{entity}-{comment}`, or `-{parent}-{reply}`), links to a post's comments `#QUELORA-E-{entity}`, as
 * the server-rendered latest comments and the notification e-mails do.
 */
final class SiteBlocks
{
    /** The editor script's handle (`build/blocks.js`), shared by the three blocks. */
    public const SCRIPT_HANDLE = 'quelora-comments-blocks';

    /** The blocks' stylesheet's handle (`blocks/style.css`), shared by the three blocks. */
    public const STYLE_HANDLE = 'quelora-comments-blocks';

    /** The build entry of the editor script. */
    public const SCRIPT_ENTRY = 'blocks';

    /** Seconds a cached list lives at most. */
    public const TTL = 300;

    /** Class of every block's element; its parts use it as their prefix. */
    public const CSS_CLASS = 'quelora-block';

    /** Size of an avatar, in CSS pixels. */
    private const AVATAR_SIZE = 32;

    /** The WordPress status of a public post. */
    private const PUBLISHED = 'publish';

    /** @var Closure(): bool */
    private Closure $cloud;

    /** @var Closure(): bool */
    private Closure $editor;

    /**
     * @param BlockListsQuery     $lists    The lists' statements.
     * @param EnabledPostTypes    $types    The post types that take comments.
     * @param SitePostConfigStore $defaults The site's post defaults (whether a post's comments open).
     * @param CacheService        $cache    The versioned cache.
     * @param Clock               $clock    Now, for the periods.
     * @param BuildAsset          $build    The plugin's build (the editor script).
     * @param string              $pluginDir Absolute path of the plugin folder, with a trailing slash.
     * @param string              $pluginUrl URL of the plugin folder, with a trailing slash.
     * @param string              $version   The plugin's version, for the stylesheet's address.
     * @param Closure(): bool     $cloud     Whether the site is in cloud mode.
     * @param (Closure(): bool)|null $editor Whether the request renders a preview for someone who edits posts; by
     *                                       default a REST request (the editor's ServerSideRender) by such a user.
     */
    public function __construct(
        private BlockListsQuery $lists,
        private EnabledPostTypes $types,
        private SitePostConfigStore $defaults,
        private CacheService $cache,
        private Clock $clock,
        private BuildAsset $build,
        private string $pluginDir,
        private string $pluginUrl,
        private string $version,
        Closure $cloud,
        ?Closure $editor = null
    ) {
        $this->cloud = $cloud;
        $this->editor = $editor ?? static fn (): bool => wp_is_serving_rest_request() && current_user_can('edit_posts');
    }

    /**
     * Registers the hooks: the blocks on `init`, and the version bump of the WordPress post changes the lists follow.
     * In cloud mode the blocks read nothing, so nothing is bumped; the switch back to local mode recounts, which bumps.
     */
    public function register(): void
    {
        add_action('init', [$this, 'registerBlocks']);
        if (($this->cloud)()) {
            return;
        }
        add_action('transition_post_status', [$this, 'onPostStatus'], 10, 3);
        add_action('trashed_post', [$this, 'invalidate']);
        add_action('deleted_post', [$this, 'invalidate']);
    }

    /**
     * Registers the editor script, the stylesheet and the three block types from their `block.json`.
     */
    public function registerBlocks(): void
    {
        $asset = $this->build->asset(self::SCRIPT_ENTRY);
        if (null !== $asset) {
            wp_register_script(
                self::SCRIPT_HANDLE,
                $this->build->url(self::SCRIPT_ENTRY . '.js'),
                $asset['dependencies'],
                $asset['version'],
                true
            );
            wp_set_script_translations(self::SCRIPT_HANDLE, 'quelora-comments', $this->build->languagesDir());
        }
        wp_register_style(self::STYLE_HANDLE, $this->pluginUrl . 'blocks/style.css', [], $this->version);
        $registry = WP_Block_Type_Registry::get_instance();
        foreach (BlockOptions::BLOCKS as $block) {
            if ($registry->is_registered(BlockOptions::BLOCK_NAMESPACE . '/' . $block)) {
                continue; // A second init (WP-CLI, tests) keeps the first registration.
            }
            register_block_type(
                $this->pluginDir . 'blocks/' . $block,
                ['render_callback' => fn (array $attributes): string => $this->render($block, $attributes)]
            );
        }
    }

    /**
     * A post that was or becomes published changes what the lists show (a title, a password, a status).
     */
    public function onPostStatus(string $new, string $old, mixed $post = null): void
    {
        if (self::PUBLISHED === $new || self::PUBLISHED === $old) {
            $this->invalidate();
        }
    }

    /**
     * Invalidates every cached list.
     */
    public function invalidate(): void
    {
        $this->cache->bump(CacheService::blocks());
    }

    /**
     * A block's markup: its element with the list, or '' when nothing may be shown (cloud mode for visitors, a
     * database fault).
     *
     * @param string               $block      One of BlockOptions::BLOCKS.
     * @param array<string, mixed> $attributes The block's attributes.
     */
    public function render(string $block, array $attributes): string
    {
        $options = BlockOptions::of($block, $attributes);
        if (($this->cloud)()) {
            return ($this->editor)() ? $this->wrap($options, self::paragraph(
                'notice',
                __(
                    'In cloud mode this block is hidden from visitors: Quelora Cloud serves the comments.',
                    'quelora-comments'
                )
            )) : '';
        }
        try {
            $inner = $this->cache->remember(
                $options->cacheKey(determine_locale()),
                [CacheService::blocks()],
                self::TTL,
                fn (): string => $this->inner($options)
            );
        } catch (DatabaseError) {
            return '';
        }

        return $this->wrap($options, $inner);
    }

    /**
     * The list of a block, or the line that says it is empty.
     *
     * @throws DatabaseError
     */
    private function inner(BlockOptions $options): string
    {
        $since = $options->since($this->clock->milliseconds());
        $since = null === $since ? null : SqlDateTime::fromMilliseconds($since);

        return match ($options->block) {
            BlockOptions::RECENT_COMMENTS => $this->recentComments($options),
            BlockOptions::MOST_COMMENTED => $this->mostCommented($options, $since),
            default => $this->topCommenters($options, $since),
        };
    }

    /**
     * Recent comments: author, post, date and excerpt of the newest comments.
     *
     * @throws DatabaseError
     */
    private function recentComments(BlockOptions $options): string
    {
        $rows = $this->opened(
            $this->lists->recentComments($this->types->all(), $this->overRead($options)),
            $options->count
        );
        $items = [];
        foreach ($rows as $row) {
            $permalink = get_permalink($row['wp_post_id']);
            if (!is_string($permalink) || '' === $permalink) {
                continue;
            }
            $ids = null === $row['parent'] ? [$row['_id']] : [$row['parent'], $row['_id']];
            $link = sprintf(
                '<a class="%1$s__link" href="%2$s">%3$s</a>',
                esc_attr(self::CSS_CLASS),
                esc_url($permalink . '#QUELORA-Q-' . implode('-', [$row['entity'], ...$ids])),
                esc_html(self::title($row['wp_post_id']))
            );
            /* translators: 1: a member's name, 2: the title of the post the member commented on, as a link. */
            $meta = sprintf(esc_html__('%1$s on %2$s', 'quelora-comments'), self::author($row['name']), $link);
            // The text as written, cut to its first words (WordPress counts characters in languages without spaces).
            $excerpt = $options->excerptWords > 0
                ? wp_trim_words($row['excerpt'], $options->excerptWords, "\u{2026}")
                : '';
            $items[] = sprintf(
                '<li class="%1$s__item">%2$s<div class="%1$s__body"><p class="%1$s__meta">%3$s%4$s</p>%5$s</div></li>',
                esc_attr(self::CSS_CLASS),
                $this->avatar($options, $row['picture']),
                $meta,
                self::time($row['created_at']),
                '' === $excerpt ? '' : self::paragraph('excerpt', $excerpt)
            );
        }

        return self::listOf($items, __('No comments to show.', 'quelora-comments'));
    }

    /**
     * Most commented posts: each post's title and its comment count, which opens its comments.
     *
     * @throws DatabaseError
     */
    private function mostCommented(BlockOptions $options, ?string $since): string
    {
        $rows = $this->opened(
            $this->lists->mostCommented($this->types->all(), $since, $this->overRead($options)),
            $options->count
        );
        $items = [];
        foreach ($rows as $row) {
            $permalink = get_permalink($row['wp_post_id']);
            if (!is_string($permalink) || '' === $permalink) {
                continue;
            }
            $items[] = sprintf(
                '<li class="%1$s__item"><div class="%1$s__body"><a class="%1$s__link" href="%2$s">%3$s</a> '
                . '<a class="%1$s__count" href="%4$s">%5$s</a></div></li>',
                esc_attr(self::CSS_CLASS),
                esc_url($permalink),
                esc_html(self::title($row['wp_post_id'])),
                esc_url($permalink . '#QUELORA-E-' . $row['entity']),
                esc_html(self::comments($row['comments']))
            );
        }

        return self::listOf($items, __('No commented posts to show.', 'quelora-comments'));
    }

    /**
     * Top commenters: each member's name and comment count. No link: no page of the site is sure to load the widget
     * that would open a profile (as the follow e-mails, NotificationEmailJob).
     *
     * @throws DatabaseError
     */
    private function topCommenters(BlockOptions $options, ?string $since): string
    {
        $items = [];
        foreach ($this->lists->topCommenters($since, $options->count) as $row) {
            $items[] = sprintf(
                '<li class="%1$s__item">%2$s<div class="%1$s__body">%3$s '
                . '<span class="%1$s__count">%4$s</span></div></li>',
                esc_attr(self::CSS_CLASS),
                $this->avatar($options, $row['picture']),
                self::author($row['name']),
                esc_html(self::comments($row['comments']))
            );
        }

        return self::listOf($items, __('No commenters to show.', 'quelora-comments'));
    }

    /**
     * Rows read for a list of posts: more than it shows, since posts whose comments the widget does not open are left
     * out afterwards (their `config` is JSON the statement cannot filter).
     */
    private function overRead(BlockOptions $options): int
    {
        return min(BlockListsQuery::MAX_PAGE, 3 * $options->count);
    }

    /**
     * The first rows whose post lets a visitor open its comments, as the server-rendered latest comments decide it
     * (the widget shows the bar and its comments button: `visibility` public and `interaction.allow_comments` on), so
     * no link leads to comments the widget would not open. Their WordPress posts are then loaded in one query.
     *
     * @template T of array{wp_post_id: int, config: ?string}
     * @param list<T> $rows
     * @return list<T>
     */
    private function opened(array $rows, int $count): array
    {
        $defaults = $this->defaults->current();
        $kept = [];
        foreach ($rows as $row) {
            $config = EffectivePostConfig::resolve(
                $defaults,
                null === $row['config'] ? null : json_decode($row['config'], true)
            );
            $interaction = is_array($config['interaction'] ?? null) ? $config['interaction'] : [];
            if ('public' === ($config['visibility'] ?? null) && true === ($interaction['allow_comments'] ?? null)) {
                $kept[] = $row;
            }
            if (count($kept) >= $count) {
                break;
            }
        }
        if ([] !== $kept) {
            _prime_post_caches(array_values(array_unique(array_column($kept, 'wp_post_id'))), false, false);
        }

        return $kept;
    }

    /**
     * The block's element around its list, with the classes and styles of the block's supports.
     */
    private function wrap(BlockOptions $options, string $inner): string
    {
        // Outside a block's rendering (a direct call) WordPress has no supports to apply: the class it would give.
        $attributes = null === WP_Block_Supports::$block_to_render
            ? sprintf(
                'class="%s"',
                esc_attr('wp-block-' . str_replace('/', '-', $options->name()) . ' ' . self::CSS_CLASS)
            )
            : get_block_wrapper_attributes(['class' => self::CSS_CLASS]);

        return sprintf('<div %1$s>%2$s</div>', $attributes, $inner);
    }

    /**
     * A member's picture, when the block shows avatars, the site shows avatars (Settings → Discussion) and the member
     * has a picture at a web address; '' otherwise.
     */
    private function avatar(BlockOptions $options, ?string $picture): string
    {
        if (!$options->avatars || null === $picture || !get_option('show_avatars')) {
            return '';
        }
        $url = esc_url($picture, ['http', 'https']);
        if ('' === $url) {
            return '';
        }

        return sprintf(
            '<img class="%1$s__avatar" src="%2$s" alt="" width="%3$d" height="%3$d" loading="lazy" decoding="async">',
            esc_attr(self::CSS_CLASS),
            $url,
            self::AVATAR_SIZE
        );
    }

    /**
     * A member's name as the thread shows it (the profile's handle).
     */
    private static function author(string $name): string
    {
        return sprintf(
            '<span class="%1$s__author">%2$s</span>',
            esc_attr(self::CSS_CLASS),
            esc_html('' === $name ? __('Member', 'quelora-comments') : $name)
        );
    }

    /**
     * A post's title as text; "(no title)" as WordPress shows an untitled post.
     */
    private static function title(int $postId): string
    {
        $title = trim(wp_strip_all_tags(get_the_title($postId)));

        return '' === $title ? __('(no title)', 'quelora-comments') : html_entity_decode($title, ENT_QUOTES, 'UTF-8');
    }

    /**
     * "N comments", in the site's language and number format.
     */
    private static function comments(int $count): string
    {
        return sprintf(
            /* translators: %s: number of comments on a post or by a member, in a block's list. */
            _nx('%s comment', '%s comments', $count, 'count in a block', 'quelora-comments'),
            number_format_i18n($count)
        );
    }

    /**
     * A comment's date in the site's format and time zone, preceded by a space, or '' without a readable date.
     */
    private static function time(string $createdAt): string
    {
        try {
            $seconds = intdiv(SqlDateTime::toMilliseconds($createdAt), 1000);
        } catch (InvalidArgumentException) {
            return '';
        }
        $shown = wp_date((string) get_option('date_format'), $seconds);

        return false === $shown ? '' : sprintf(
            ' <time class="%1$s__date" datetime="%2$s">%3$s</time>',
            esc_attr(self::CSS_CLASS),
            esc_attr(gmdate('c', $seconds)),
            esc_html($shown)
        );
    }

    /**
     * An ordered list of items, or a paragraph that says there is nothing to show.
     *
     * @param list<string> $items Escaped items.
     */
    private static function listOf(array $items, string $empty): string
    {
        if ([] === $items) {
            return self::paragraph('empty', $empty);
        }

        return sprintf('<ol class="%1$s__list">%2$s</ol>', esc_attr(self::CSS_CLASS), implode('', $items));
    }

    /**
     * A paragraph of text with a part's class.
     */
    private static function paragraph(string $part, string $text): string
    {
        return sprintf('<p class="%1$s__%2$s">%3$s</p>', esc_attr(self::CSS_CLASS), esc_attr($part), esc_html($text));
    }
}
