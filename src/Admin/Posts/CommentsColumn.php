<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Posts;

use Closure;
use Quelora\Comments\Admin\App\AdminPage;
use Quelora\Comments\Domain\Posts\CommentCounts;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Frontend\ActivePage;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostCommentCounts;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use WP_Post;
use WP_Query;
use WP_Screen;

/**
 * The "Comments" column of the posts lists (`edit.php`, task 3.15, decision D139): on the lists of the post types that
 * take Quelora comments, WordPress's own column is replaced by one with Quelora's count, in WordPress's look.
 *
 * - The header is WordPress's own (its speech bubble and "Comments", in the user's language), never the plugin's name.
 * - The cell is WordPress's comment bubble: the count, linked to the post's comments in the admin app
 *   (`tab=posts&view=comments&post=<_id>`) for users who may moderate (the admin app's capability for that view), as
 *   plain text for the others, and "—" when the post has no Quelora comments, as WordPress prints it. Quelora has no
 *   comments waiting for approval (a comment is published or refused when it is sent), so there is no red "pending"
 *   bubble. Counts come from CommentCounts: one query for the whole page.
 * - Sorting by the column sorts by Quelora's count, through a join on the Quelora posts table; in cloud mode the counts
 *   live in snapshots outside the database and the column is not sortable.
 *
 * WordPress styles its bubble through the cell's `column-comments` class, which a column of another key does not get;
 * the cell's wrapper carries that class, so WordPress's own rules (wide and narrow screens) draw the bubble, and a few
 * rules give the column WordPress's width. Nothing changes while the original plugin is active (decision D43).
 */
final class CommentsColumn
{
    /** The tags and attributes of a cell, which renderCell() keeps when it prints one (escaping at output). */
    private const CELL_HTML = [
        'div' => ['class' => true],
        'span' => ['class' => true, 'aria-hidden' => true],
        'a' => ['href' => true, 'class' => true],
    ];

    /** The column's key. */
    public const KEY = 'quelora-comments';

    /** The `orderby` value of the sort by Quelora's count. */
    public const ORDERBY = 'quelora_comments';

    /** WordPress's own column and sort key. */
    private const NATIVE = 'comments';

    /** The column's width and header, as WordPress gives its own (wp-admin/css/list-tables.css). */
    private const STYLE = '.fixed .column-quelora-comments{width:5.5em;text-align:start}'
        . '.fixed .column-quelora-comments .vers{padding-inline-start:3px}'
        . '.column-quelora-comments .post-com-count-wrapper{width:auto}';

    /** @var Closure(): bool */
    private Closure $legacyPluginActive;

    /**
     * @param EnabledPostTypes       $types              The post types that take comments.
     * @param CommentCounts          $counts             The Quelora counts of the request's posts.
     * @param PostCommentCounts      $sort               The sort by count, in local mode.
     * @param (Closure(): bool)|null $legacyPluginActive Whether the original plugin is loaded; detected by default.
     */
    public function __construct(
        private EnabledPostTypes $types,
        private CommentCounts $counts,
        private PostCommentCounts $sort,
        ?Closure $legacyPluginActive = null
    ) {
        $this->legacyPluginActive = $legacyPluginActive
            ?? static fn (): bool => class_exists(ActivePage::LEGACY_PLUGIN_CLASS, false);
    }

    /**
     * Hooks the column to the posts lists.
     */
    public function register(): void
    {
        add_action('load-edit.php', [$this, 'onLoad']);
    }

    /**
     * `load-edit.php`: on the list of an enabled post type, replaces the column and its sort.
     */
    public function onLoad(): void
    {
        $screen = get_current_screen();
        $type = $screen instanceof WP_Screen ? $screen->post_type : '';
        if (!$this->handles($type)) {
            return;
        }
        add_filter('manage_' . $type . '_posts_columns', [$this, 'onColumns'], 20);
        add_action('manage_' . $type . '_posts_custom_column', [$this, 'renderCell'], 10, 2);
        add_filter('manage_edit-' . $type . '_sortable_columns', [$this, 'onSortableColumns'], 20);
        add_filter('hidden_columns', [$this, 'onHiddenColumns'], 10, 2);
        add_action('admin_enqueue_scripts', [$this, 'enqueueStyle']);
        if (!$this->counts->fromCloud()) {
            add_filter('posts_clauses', [$this, 'onPostsClauses'], 10, 2);
        }
    }

    /**
     * Whether the list of this post type gets the column.
     */
    public function handles(string $postType): bool
    {
        return '' !== $postType && $this->types->isEnabled($postType) && !($this->legacyPluginActive)();
    }

    /**
     * `manage_{type}_posts_columns`: puts the column where WordPress's was, with WordPress's header. A list without
     * that column (a type without comments, or the drafts view) is left as it is.
     *
     * @param mixed $columns Key => header.
     * @return mixed The columns.
     */
    public function onColumns(mixed $columns): mixed
    {
        if (!is_array($columns) || !array_key_exists(self::NATIVE, $columns)) {
            return $columns;
        }
        $replaced = [];
        foreach ($columns as $key => $header) {
            if (self::NATIVE === $key) {
                $replaced[self::KEY] = $header;
            } else {
                $replaced[$key] = $header;
            }
        }

        return $replaced;
    }

    /**
     * `manage_edit-{type}_sortable_columns`: the column sorts by Quelora's count, with WordPress's labels for the
     * sort; in cloud mode it does not sort.
     *
     * @param mixed $sortable Key => sort.
     * @return mixed The sortable columns.
     */
    public function onSortableColumns(mixed $sortable): mixed
    {
        if (!is_array($sortable) || !array_key_exists(self::NATIVE, $sortable)) {
            return $sortable;
        }
        $native = $sortable[self::NATIVE];
        unset($sortable[self::NATIVE]);
        if (!$this->counts->fromCloud()) {
            $sort = is_array($native) ? $native : [$native, false];
            $sort[0] = self::ORDERBY;
            $sortable[self::KEY] = $sort;
        }

        return $sortable;
    }

    /**
     * `hidden_columns`: a user who hid WordPress's column does not see this one either.
     *
     * @param mixed $hidden The hidden column keys.
     * @param mixed $screen The screen.
     * @return mixed The hidden column keys.
     */
    public function onHiddenColumns(mixed $hidden, mixed $screen = null): mixed
    {
        if (
            is_array($hidden)
            && $screen instanceof WP_Screen
            && 'edit' === $screen->base
            && in_array(self::NATIVE, $hidden, true)
            && !in_array(self::KEY, $hidden, true)
        ) {
            $hidden[] = self::KEY;
        }

        return $hidden;
    }

    /**
     * The column's width, on the posts list.
     */
    public function enqueueStyle(): void
    {
        wp_add_inline_style('list-tables', self::STYLE);
    }

    /**
     * `manage_{type}_posts_custom_column`: prints the cell.
     *
     * @param mixed $column The column's key.
     * @param mixed $postId The row's post.
     */
    public function renderCell(mixed $column, mixed $postId): void
    {
        if (self::KEY !== $column || !is_numeric($postId)) {
            return;
        }
        echo wp_kses($this->cell((int) $postId), self::CELL_HTML);
    }

    /**
     * The cell of a post: WordPress's bubble with Quelora's count, "—" without comments, nothing for a user who may
     * not see the post's comments (WordPress's own rule, WP_List_Table::comments_bubble()).
     */
    public function cell(int $postId): string
    {
        $post = get_post($postId);
        if (!$post instanceof WP_Post) {
            return '';
        }
        if (
            !current_user_can('edit_post', $post->ID)
            && (post_password_required($post) || !current_user_can('read_post', $post->ID))
        ) {
            return '';
        }
        $count = $this->counts->find($post->ID);
        if (null === $count || $count->count <= 0) {
            $bubble = sprintf(
                '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">%s</span>',
                esc_html__('No comments', 'quelora-comments')
            );
        } else {
            $number = number_format_i18n($count->count);
            $inner = sprintf(
                '<span aria-hidden="true" class="comment-count-approved">%s</span>'
                . '<span class="screen-reader-text">%s</span>',
                esc_html($number),
                /* translators: %s: number of comments on the post. */
                esc_html(sprintf(_n('%s comment', '%s comments', $count->count, 'quelora-comments'), $number))
            );
            $url = $this->commentsUrl($post, $count->postId);
            $bubble = null === $url
                ? '<span class="post-com-count post-com-count-approved">' . $inner . '</span>'
                : sprintf('<a class="post-com-count post-com-count-approved" href="%s">%s</a>', esc_url($url), $inner);
        }

        return '<div class="post-com-count-wrapper column-comments">' . $bubble . '</div>';
    }

    /**
     * `posts_clauses`: the sort by Quelora's count, on the posts list's own query only.
     *
     * @param mixed $clauses The query's clauses.
     * @param mixed $query   The query.
     * @return mixed The clauses.
     */
    public function onPostsClauses(mixed $clauses, mixed $query = null): mixed
    {
        if (
            !is_array($clauses)
            || !$query instanceof WP_Query
            || !$query->is_main_query()
            || self::ORDERBY !== $query->get('orderby')
        ) {
            return $clauses;
        }
        $clauses['join'] = (is_string($clauses['join'] ?? null) ? $clauses['join'] : '') . $this->sort->sortJoin();
        $clauses['orderby'] = $this->sort->sortOrder('ASC' === strtoupper((string) $query->get('order')));

        return $clauses;
    }

    /**
     * The admin app's view of the post's comments, or null when there is none to open or the user may not open it.
     *
     * @param string|null $queloraPostId The Quelora post's `_id`.
     */
    private function commentsUrl(WP_Post $post, ?string $queloraPostId): ?string
    {
        if (
            null === $queloraPostId
            || 'trash' === $post->post_status
            || !current_user_can(AdminCapability::CONTENT)
        ) {
            return null;
        }

        return add_query_arg(
            ['page' => AdminPage::SLUG, 'tab' => 'posts', 'view' => 'comments', 'post' => $queloraPostId],
            admin_url('admin.php')
        );
    }
}
