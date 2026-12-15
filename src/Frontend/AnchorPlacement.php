<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Frontend;

use Closure;
use Quelora\Comments\Api\Public\Posts\StatsController;
use WP_Block;

/**
 * Places the widget's anchor on the active post and takes the place of WordPress's own comments there.
 *
 * The anchor is the original plugin's `<div data-entity-anchor="post-{ID}" class="quelora-interaction-node">`, kept
 * for themes that style it, around the deterministic marker the widget looks for (`span.ql-deterministic`, decision
 * D17, specs/widget-integration.md §5.2). The widget hashes `post-{ID}` into the entity id (specs/identifiers.md).
 *
 * Placement follows the original plugin's default strategy (`both`): after the post content, or, when the content was
 * not rendered through the main loop, in the comments area. Only one anchor is printed per post: the original printed
 * two, and only the first received the bar.
 *
 * On listings (decision D37) each listed post gets the same anchor after its content or its excerpt in the main loop
 * (`the_content`, `the_excerpt`, or the Post Excerpt block of block themes); the widget draws the post's counters
 * there from one stats request for the whole page. An excerpt WordPress makes from the content runs the content
 * filters and then strips the markup, so no anchor is claimed while an excerpt is being made. A listing page gets at
 * most MAX_LISTED anchors, the first ones in page order: the widget asks for the counters of every anchor of the page
 * in one stats request, which refuses more entities than that (specs/public-api.md Q10, decision D75), and then no
 * bar of the page would show. Posts past the cap get no anchor.
 *
 * Native comments are replaced rather than hidden with CSS (§6.2): a hidden form is still there for bots to post, and
 * WordPress comments are not shown by the widget anyway. Classic themes get a comments template that only prints the
 * anchor when it is still missing; block themes get the same through the Comments block, and a stray Comments Form
 * block renders nothing.
 *
 * The anchor reserves the height of the widget's interaction bar before the widget loads (specs/widget-integration.md
 * §5.3), so the bar appears without moving the content below it (no layout shift). The bar is 24 px high: its icons
 * are 24 px SVGs and its counts are smaller (measured by the end-to-end suite, which checks the two still match).
 *
 * The active post's anchor also holds the server-rendered list of its latest comments, after the marker
 * (RecentComments): the widget draws its bar before the marker and leaves the rest of the anchor alone, so the list is
 * hidden by style() instead, from the first paint wherever scripting is on.
 *
 * While the administrator shows comments in the page on desktop (decision D146, plan specs/inline-thread.md §13
 * items 3 and 4), the active post's list is wrapped in the page container the widget looks for
 * (`div.quelora-inline-thread[data-quelora-inline-thread="post-{ID}"]`), printed even when the list is empty, and the
 * list is hidden only at mobile widths: at desktop widths it stays visible from the first paint and the widget's
 * thread takes its place without moving what follows. Listings never get the container.
 */
final class AnchorPlacement
{
    /**
     * Fired by the replacement comments template.
     */
    public const COMMENTS_AREA_ACTION = 'quelora_comments_area';

    /**
     * The inline stylesheet that reserves the bar's height.
     */
    public const STYLE_HANDLE = 'quelora-comments-anchor';

    /**
     * Height of the widget's interaction bar, in pixels.
     */
    public const BAR_HEIGHT = 24;

    /**
     * Most anchors on one listing page: the entities one stats request accepts.
     */
    public const MAX_LISTED = StatsController::MAX_ENTITIES;

    /**
     * The page container's class (free for themes; the widget reads only the attribute).
     */
    public const INLINE_CLASS = 'quelora-inline-thread';

    /**
     * Height, in pixels, reserved at desktop widths for the page container before the widget's comments box shows:
     * the container's height with the box empty, as a guest sees it (its margins, the heading with the order, the
     * login prompt, the empty notice), measured on the default theme by the end-to-end suite
     * (tests/e2e/inline-thread.spec.mjs), which checks the two still match. A list taller than it keeps its own
     * height.
     */
    public const INLINE_MIN_HEIGHT = 317;

    /**
     * The widest viewport, in CSS pixels, that keeps the comments drawer: the widget's breakpoint is 769 px.
     */
    public const MOBILE_MAX_WIDTH = 768;

    /**
     * Ids of the posts whose anchor is already on the page.
     *
     * @var array<int, true>
     */
    private array $placed = [];

    /**
     * @param ActivePage          $page         Which post shows Quelora.
     * @param string              $templatePath The replacement comments template.
     * @param RecentComments      $recent       The active post's latest comments.
     * @param (Closure(): bool)|null $inlineThread Whether the administrator shows the thread in the page on desktop
     *                                          (WidgetConfig::inlineDesktop()); null for the drawer.
     */
    public function __construct(
        private ActivePage $page,
        private string $templatePath,
        private RecentComments $recent,
        private ?Closure $inlineThread = null
    ) {
    }

    /**
     * The anchor of a post. Deterministic: the same for every visitor.
     *
     * @param string $inner        Markup placed after the marker, already escaped: the list of RecentComments, or ''.
     * @param bool   $inlineThread Wrap $inner in the page container of the thread in the page (the active post, with
     *                             the setting on), even when $inner is ''.
     */
    public static function markup(
        int $postId,
        string $permalink,
        string $inner = '',
        bool $inlineThread = false
    ): string {
        ob_start();
        self::printOpening($postId, $permalink, $inlineThread);
        $opening = (string) ob_get_clean();

        return $opening . $inner . ($inlineThread ? '</div></div>' : '</div>');
    }

    /**
     * The page's rules. Themes may override them: they are plain class selectors.
     *
     * - The anchor reserves the bar's height.
     * - The server-rendered list is hidden wherever scripting is on, since the widget shows the comments there; in a
     *   browser without the `scripting` media feature, once the widget's bar (`.ql-interaction`, inserted before the
     *   marker) is in the anchor.
     * - Without scripting, the link that opens the widget is hidden: the `<noscript>` notice says why instead.
     *
     * With the thread in the page on desktop ($inlineThread, decision D146), the list is hidden that way only at mobile
     * widths, where the drawer shows the comments; at desktop widths it stays visible, so it takes its space before
     * the widget runs and the thread replaces it in place. There the page container reserves the height of the
     * widget's empty thread wherever scripting is on, for a post whose list is empty or shorter; the reservation
     * stays when the widget adds its (still hidden) section to the container, which `:empty` would not. What the
     * widget hides in the container (the `hidden` attribute on the list it takes over) stays hidden even under a
     * theme rule that sets `display` on sections. The container is its own block formatting context, so the
     * margins of what it holds (the list's heading, then the widget's) never collapse through it: swapping one for
     * the other does not move it.
     */
    public static function style(bool $inlineThread = false): string
    {
        $list = '.' . RecentComments::CSS_CLASS;
        $css = '.quelora-interaction-node{min-height:' . self::BAR_HEIGHT . 'px}';
        if (!$inlineThread) {
            return $css
                . '@media (scripting:enabled){' . $list . '{display:none}}'
                . '.ql-interaction~' . $list . '{display:none}'
                . '@media (scripting:none){' . $list . '__more{display:none}}';
        }
        $mobile = '(max-width:' . self::MOBILE_MAX_WIDTH . 'px)';
        $container = '.' . self::INLINE_CLASS;

        return $css
            . '@media (scripting:enabled) and ' . $mobile . '{' . $list . '{display:none}}'
            . '@media ' . $mobile . '{.ql-interaction~' . $container . ' ' . $list . '{display:none}}'
            . '@media (scripting:none){' . $list . '__more{display:none}}'
            . $container . '{display:flow-root}'
            . $container . '>[hidden]{display:none}'
            . '@media (scripting:enabled) and (min-width:' . (self::MOBILE_MAX_WIDTH + 1) . 'px){'
            . $container . '{min-height:' . self::INLINE_MIN_HEIGHT . 'px}}';
    }

    /**
     * `wp_enqueue_scripts`: prints the reserving rule in the head of a page that shows Quelora. It is inline, so it
     * costs no request, and in the head, so it applies before the anchor is painted.
     */
    public function onEnqueueScripts(): void
    {
        if (null === $this->page->post() && !$this->page->isListing()) {
            return;
        }
        wp_register_style(self::STYLE_HANDLE, false, [], QUELORA_COMMENTS_VERSION);
        wp_enqueue_style(self::STYLE_HANDLE);
        wp_add_inline_style(self::STYLE_HANDLE, self::style($this->inlineThread()));
    }

    /**
     * `the_content`: appends the anchor to the active post's content in the main loop. Other renderings of the
     * content (excerpts, feeds, widgets, a theme's meta tags) are left alone.
     *
     * @param mixed $content The filtered content.
     * @return mixed
     */
    public function onContent(mixed $content): mixed
    {
        if (!is_string($content) || !self::inMainLoop() || doing_filter('get_the_excerpt')) {
            return $content;
        }

        return $content . $this->claim((int) get_the_ID());
    }

    /**
     * `the_excerpt`: appends the anchor to the excerpt of a listed post in the main loop of a listing.
     *
     * @param mixed $excerpt The filtered excerpt.
     * @return mixed
     */
    public function onExcerpt(mixed $excerpt): mixed
    {
        if (!is_string($excerpt) || !self::inMainLoop()) {
            return $excerpt;
        }

        return $excerpt . $this->claimListed((int) get_the_ID());
    }

    /**
     * `render_block_core/post-excerpt`: the Post Excerpt block of block themes, which does not run `the_excerpt`.
     *
     * @param mixed $content The rendered block.
     * @param mixed $block   The parsed block.
     * @param mixed $context The block instance.
     * @return mixed
     */
    public function onExcerptBlock(mixed $content, mixed $block = null, mixed $context = null): mixed
    {
        if (!is_string($content) || !self::inMainLoop()) {
            return $content;
        }

        return $content . $this->claimListed(self::blockPostId($context));
    }

    /**
     * Whether an anchor was printed on this page.
     */
    public function placedAny(): bool
    {
        return [] !== $this->placed;
    }

    /**
     * `comments_template`: the replacement template on the active post.
     *
     * @param mixed $template Path of the theme's comments template.
     * @return mixed
     */
    public function onCommentsTemplate(mixed $template): mixed
    {
        return $this->page->isActiveFor((int) get_the_ID()) ? $this->templatePath : $template;
    }

    /**
     * The replacement template's action: prints the anchor unless the content already holds it. It prints what
     * markup() returns, escaping each value as it prints it (WordPress.org: escape late), and the latest comments
     * through RecentComments::print().
     */
    public function renderCommentsArea(): void
    {
        $postId = (int) get_the_ID();
        if (!$this->claims($postId)) {
            return;
        }
        $permalink = self::permalink($postId);
        $active = $this->page->isActiveFor($postId);
        $inline = $active && $this->inlineThread();
        self::printOpening($postId, $permalink, $inline);
        if ($active) {
            $this->recent->print($postId, $permalink);
        }
        echo $inline ? '</div></div>' : '</div>';
    }

    /**
     * `render_block_core/comments`: the Comments block of block themes. In its legacy form the block renders the
     * comments template, which already went through onCommentsTemplate().
     *
     * @param mixed $content The rendered block.
     * @param mixed $block   The parsed block.
     * @param mixed $context The block instance.
     * @return mixed
     */
    public function onCommentsBlock(mixed $content, mixed $block = null, mixed $context = null): mixed
    {
        $postId = self::blockPostId($context);
        if (!$this->page->isActiveFor($postId)) {
            return $content;
        }
        if (is_string($content) && str_contains($content, 'data-entity-anchor=')) {
            return $content;
        }

        return $this->claim($postId);
    }

    /**
     * `render_block_core/post-comments-form`: a Comments Form block outside the Comments block renders nothing on
     * the active post.
     *
     * @param mixed $content The rendered block.
     * @param mixed $block   The parsed block.
     * @param mixed $context The block instance.
     * @return mixed
     */
    public function onCommentsFormBlock(mixed $content, mixed $block = null, mixed $context = null): mixed
    {
        return $this->page->isActiveFor(self::blockPostId($context)) ? '' : $content;
    }

    /**
     * The anchor of the post when it is the active post or a listed one and its anchor is not on the page yet,
     * otherwise ''.
     */
    private function claim(int $postId): string
    {
        if (!$this->claims($postId)) {
            return '';
        }
        $permalink = self::permalink($postId);
        $active = $this->page->isActiveFor($postId);
        $inner = $active ? $this->recent->html($postId, $permalink) : '';

        return self::markup($postId, $permalink, $inner, $active && $this->inlineThread());
    }

    /**
     * The anchor of a listed post whose anchor is not on the page yet, while the page holds fewer than MAX_LISTED,
     * otherwise ''.
     */
    private function claimListed(int $postId): string
    {
        return $this->page->isActiveFor($postId) ? '' : $this->claim($postId);
    }

    /**
     * Whether the post's anchor goes here, and if so marks it placed: the active post, or a listed one while the page
     * holds fewer than MAX_LISTED (a listing has no active post, so every anchor placed on it is a listed one); once
     * per page. The active post's anchor holds its latest comments.
     */
    private function claims(int $postId): bool
    {
        if (
            !$this->page->isActiveFor($postId)
            && (count($this->placed) >= self::MAX_LISTED || !$this->page->isListedFor($postId))
        ) {
            return false;
        }
        if (isset($this->placed[$postId])) {
            return false;
        }
        $this->placed[$postId] = true;

        return true;
    }

    /**
     * Prints the anchor's opening tag and marker, then the page container's opening tag when $inlineThread.
     */
    private static function printOpening(int $postId, string $permalink, bool $inlineThread): void
    {
        $nodeId = 'post-' . $postId;
        printf(
            '<div data-entity-anchor="%1$s" class="quelora-interaction-node">'
            . '<span class="ql-deterministic" data-entity="%1$s" data-href="%2$s"></span>',
            esc_attr($nodeId),
            esc_url($permalink)
        );
        if ($inlineThread) {
            printf(
                '<div class="%1$s" data-quelora-inline-thread="%2$s">',
                esc_attr(self::INLINE_CLASS),
                esc_attr($nodeId)
            );
        }
    }

    private static function permalink(int $postId): string
    {
        $permalink = get_permalink($postId);

        return false === $permalink ? '' : $permalink;
    }

    /**
     * Whether the administrator shows the thread in the page on desktop.
     */
    private function inlineThread(): bool
    {
        return null !== $this->inlineThread && true === ($this->inlineThread)();
    }

    /**
     * Whether the code runs in the loop of the main query.
     */
    private static function inMainLoop(): bool
    {
        return in_the_loop() && is_main_query();
    }

    /**
     * The post a block renders for: its `postId` context, or the current post.
     */
    private static function blockPostId(mixed $block): int
    {
        if ($block instanceof WP_Block && isset($block->context['postId']) && is_numeric($block->context['postId'])) {
            return (int) $block->context['postId'];
        }

        return (int) get_the_ID();
    }
}
