<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Frontend;

use Closure;
use DateTimeImmutable;
use Exception;
use Quelora\Comments\Api\Public\Posts\ThreadPages;
use Quelora\Comments\Cloud\Seo\CloudRecentComments;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\ThreadSort;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Http\KeysetPage;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Settings\Post\EffectivePostConfig;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;

/**
 * The latest comments of the active post as server-rendered HTML, for search engines, readers without JavaScript and
 * the moment before the widget starts (stage 4.7).
 *
 * The comments are the first page of `GET /posts/{entity}/thread?sort=newest` for a guest, read through the same
 * cached body (ThreadPages, decision D70), so they follow the API's rules exactly: nothing for a post the API does not
 * serve (trashed, decision D9; not published or password-protected, PostVisibility), top-level comments newest first,
 * whatever their authors' ban (a ban only stops writes, D27). Removed comments kept as placeholders over their replies
 * (D28) are left out: they hold no text. Nothing either when the widget would not let a visitor open the comments: a
 * post whose `visibility` is not `public` (the widget hides the bar) or whose `interaction.allow_comments` is off
 * (it hides the comments button). A post whose comments are closed keeps its list, as the API keeps serving it.
 *
 * Everything is printed as text: the comment as written (the widget renders its markdown; the server has no renderer),
 * the author's display name as the API gives it, never an e-mail address. The output is the same for every visitor
 * (decision D3), so the page stays cacheable.
 *
 * In cloud mode the comments live in Quelora Cloud: the list shows the post's snapshot of the cloud's public thread
 * instead (CloudRecentComments, specs/cloud-mode.md §6.2, decisions D105, D110), refreshed by a job, so the page never
 * waits on the cloud. There the post's comment settings are the cloud's, which no public route reads without counting
 * a view, so the list follows what the cloud's public thread serves to any guest.
 *
 * The list sits inside the anchor, after the widget's marker. With scripting on, a stylesheet rule hides it from the
 * first paint, so the widget's bar appears as before and nothing moves (AnchorPlacement::style()); in a browser
 * without the `scripting` media feature the list stays until the widget draws its bar, which then hides it.
 */
final class RecentComments
{
    /**
     * Filter of the number of comments listed: 0 turns the list off.
     */
    public const COUNT_FILTER = 'quelora_comments_recent_comments_count';

    /**
     * Comments listed by default.
     */
    public const DEFAULT_COUNT = 10;

    /**
     * Most comments listed: one page of the thread, the one the API caches.
     */
    public const MAX_COUNT = KeysetPage::SIZE;

    /**
     * Class of the list's element; its parts use it as their prefix.
     */
    public const CSS_CLASS = 'quelora-recent-comments';

    /**
     * Hash that makes the widget open the post's comments when it starts (the widget's `#QUELORA-E-{entity}` link).
     */
    private const OPEN_THREAD_HASH = '#QUELORA-E-';

    /** @var Closure(): mixed */
    private Closure $count;

    /**
     * @param PostRepository      $posts    Posts by entity.
     * @param ThreadPages         $pages    The cached guest thread.
     * @param SitePostConfigStore $defaults The site's post defaults.
     * @param (Closure(): mixed)|null $count The number of comments to list; DEFAULT_COUNT through COUNT_FILTER by
     *                                       default.
     * @param CloudRecentComments|null $cloud The list in cloud mode; null where the site is never in cloud mode.
     */
    public function __construct(
        private PostRepository $posts,
        private ThreadPages $pages,
        private SitePostConfigStore $defaults,
        ?Closure $count = null,
        private ?CloudRecentComments $cloud = null
    ) {
        $this->count = $count ?? static fn (): mixed => apply_filters(self::COUNT_FILTER, self::DEFAULT_COUNT);
    }

    /**
     * The list of the post's latest comments, or '' when there is nothing to show. A database fault shows nothing:
     * the page renders without the list rather than failing.
     *
     * @param int    $postId    The WordPress post.
     * @param string $permalink Its permalink.
     */
    public function html(int $postId, string $permalink): string
    {
        ob_start();
        $this->print($postId, $permalink);

        return (string) ob_get_clean();
    }

    /**
     * Prints the list of html(), escaping each value as it prints it (WordPress.org: escape late).
     *
     * @param int    $postId    The WordPress post.
     * @param string $permalink Its permalink.
     */
    public function print(int $postId, string $permalink): void
    {
        $list = $this->list($postId);
        if (null !== $list) {
            $this->render($list[0], $list[1], $list[2], $permalink);
        }
    }

    /**
     * The entity, the comment count and the comments to list, or null when there is nothing to show.
     *
     * @return array{0: string, 1: int, 2: list<array<string, mixed>>}|null
     */
    private function list(int $postId): ?array
    {
        $count = $this->count();
        if (0 === $count || $postId <= 0) {
            return null;
        }
        if (null !== $this->cloud && $this->cloud->active()) {
            return $this->cloudList($postId, $count);
        }
        try {
            $post = $this->posts->findActiveByEntity(EntityId::fromPostId($postId));
            if (null === $post || $post->commentCount <= 0 || !$this->opensComments($post)) {
                return null;
            }
            $body = $this->pages->thread($post, ThreadSort::NEWEST, null, false);
        } catch (DatabaseError) {
            return null;
        }
        $comments = array_slice(self::visible($body), 0, $count);

        return [] === $comments ? null : [$post->entity, $post->commentCount, $comments];
    }

    /**
     * The list in cloud mode, from the post's snapshot; null without one.
     *
     * @return array{0: string, 1: int, 2: list<array<string, mixed>>}|null
     */
    private function cloudList(int $postId, int $count): ?array
    {
        $snapshot = $this->cloud?->snapshot($postId);
        $comments = array_slice($snapshot['comments'] ?? [], 0, $count);
        if (null === $snapshot || [] === $comments) {
            return null;
        }
        $comments = array_map(static fn (array $comment): array => [
            'profile' => ['name' => $comment['name']],
            'text' => $comment['text'],
            'timestamp' => $comment['timestamp'],
        ], $comments);

        return [EntityId::fromPostId($postId), max($snapshot['total'], count($comments)), $comments];
    }

    /**
     * The visible comments of a thread body, in its order.
     *
     * @param array<string, mixed> $body The `/thread` body.
     * @return list<array<string, mixed>>
     */
    private static function visible(array $body): array
    {
        $list = is_array($body['comments'] ?? null) ? ($body['comments']['list'] ?? null) : null;
        $visible = [];
        foreach (is_array($list) ? $list : [] as $comment) {
            if (is_array($comment) && true === ($comment['visible'] ?? null)) {
                $visible[] = $comment;
            }
        }

        return $visible;
    }

    /**
     * The number of comments to list, from 0 to MAX_COUNT.
     */
    private function count(): int
    {
        $value = ($this->count)();

        return is_numeric($value) ? max(0, min(self::MAX_COUNT, (int) $value)) : self::DEFAULT_COUNT;
    }

    /**
     * Whether the widget lets a visitor open the post's comments: the bar is shown and holds the comments button.
     */
    private function opensComments(PostRecord $post): bool
    {
        $config = EffectivePostConfig::resolve($this->defaults->current(), $post->config);
        $interaction = is_array($config['interaction'] ?? null) ? $config['interaction'] : [];

        return 'public' === ($config['visibility'] ?? null) && true === ($interaction['allow_comments'] ?? null);
    }

    /**
     * Prints the list's markup, escaping every value as it prints it.
     *
     * @param string                     $entity   The post's entity.
     * @param int                        $total    Its comment count.
     * @param list<array<string, mixed>> $comments
     */
    private function render(string $entity, int $total, array $comments, string $permalink): void
    {
        $class = self::CSS_CLASS;
        /* translators: %s: number of comments on the post. */
        $title = sprintf(_n('%s comment', '%s comments', $total, 'quelora-comments'), number_format_i18n($total));
        printf(
            '<section class="%1$s"><h2 class="%1$s__title">%2$s</h2><ol class="%1$s__list">',
            esc_attr($class),
            esc_html($title)
        );
        foreach ($comments as $comment) {
            self::item($comment);
        }
        printf(
            '</ol><p class="%1$s__more"><a href="%2$s">%3$s</a></p>'
            . '<noscript><p class="%1$s__notice">%4$s</p></noscript></section>',
            esc_attr($class),
            esc_url($permalink . self::OPEN_THREAD_HASH . $entity),
            esc_html__('Show all comments', 'quelora-comments'),
            esc_html__('Turn on JavaScript to read all the comments and to join the conversation.', 'quelora-comments')
        );
    }

    /**
     * Prints one comment: its author, its date and its text, line breaks kept.
     *
     * @param array<string, mixed> $comment A comment object of the thread body.
     */
    private static function item(array $comment): void
    {
        $class = self::CSS_CLASS;
        $profile = $comment['profile'] ?? null;
        $name = is_array($profile) && is_string($profile['name'] ?? null) && '' !== $profile['name']
            ? $profile['name']
            : __('Member', 'quelora-comments');
        $text = is_string($comment['text'] ?? null) ? $comment['text'] : '';

        printf(
            '<li class="%1$s__comment"><p class="%1$s__meta"><span class="%1$s__author">%2$s</span>',
            esc_attr($class),
            esc_html($name)
        );
        self::time($comment['timestamp'] ?? null);
        printf(
            '</p><div class="%1$s__text"><p>%2$s</p></div></li>',
            esc_attr($class),
            nl2br(esc_html($text), false)
        );
    }

    /**
     * Prints the comment's date in the site's format and time zone, preceded by a space; nothing without a readable
     * date.
     */
    private static function time(mixed $timestamp): void
    {
        if (!is_string($timestamp)) {
            return;
        }
        try {
            $date = new DateTimeImmutable($timestamp);
        } catch (Exception) {
            return;
        }
        $shown = wp_date((string) get_option('date_format'), $date->getTimestamp());
        if (false !== $shown) {
            printf(
                ' <time datetime="%s">%s</time>',
                esc_attr(gmdate('c', $date->getTimestamp())),
                esc_html($shown)
            );
        }
    }
}
