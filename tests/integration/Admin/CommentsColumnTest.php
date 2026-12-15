<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Admin;

use Quelora\Comments\Admin\Posts\CommentsColumn;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Integration\Domain\Posts\CommentCountsTestCase;
use WP_Posts_List_Table;
use WP_Query;
use WP_Screen;

/**
 * The posts lists' "Comments" column (task 3.15, decision D139): WordPress's column, header and bubble with Quelora's
 * count, linked to the admin app for moderators, read in one statement per page, sortable by the count in local mode.
 */
final class CommentsColumnTest extends CommentCountsTestCase
{
    /** WordPress's header of its comments column, as WP_Posts_List_Table::get_columns() builds it. */
    private const NATIVE_HEADER = '<span class="vers comment-grey-bubble" title="Comments" aria-hidden="true"></span>'
        . '<span class="screen-reader-text">Comments</span>';

    private CommentsColumn $column;

    private bool $legacy = false;

    public function set_up(): void
    {
        parent::set_up();
        require_once ABSPATH . 'wp-admin/includes/admin.php';
        $this->buildColumn();
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
    }

    public function tear_down(): void
    {
        $GLOBALS['current_screen'] = null;
        $GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
        parent::tear_down();
    }

    public function test_the_column_takes_the_place_and_the_header_of_wordpress_own(): void
    {
        $columns = $this->column->onColumns(
            ['cb' => '<input>', 'title' => 'Title', 'comments' => self::NATIVE_HEADER, 'date' => 'Date']
        );

        $this->assertSame(['cb', 'title', CommentsColumn::KEY, 'date'], array_keys((array) $columns));
        $this->assertSame(self::NATIVE_HEADER, $columns[CommentsColumn::KEY], 'Never the plugin\'s name.');
        $this->assertSame(['title' => 'Title'], $this->column->onColumns(['title' => 'Title']), 'No column: as is.');
    }

    public function test_the_posts_list_of_an_enabled_type_shows_the_column(): void
    {
        $postId = $this->postWithComments(3, ['post_title' => 'Listed post']);
        $table = $this->listTable('post');

        $columns = $table->get_columns();
        $this->assertArrayNotHasKey('comments', $columns);
        $this->assertStringContainsString(
            '<span class="screen-reader-text">Comments</span>',
            $columns[CommentsColumn::KEY]
        );
        $this->assertStringNotContainsString('Quelora', $columns[CommentsColumn::KEY]);
        // As WP_List_Table::get_column_info() filters them.
        $sortable = apply_filters('manage_edit-post_sortable_columns', $table->get_sortable_columns());
        $this->assertArrayNotHasKey('comments', $sortable);
        $this->assertSame(CommentsColumn::ORDERBY, $sortable[CommentsColumn::KEY][0]);
        $this->assertFalse($sortable[CommentsColumn::KEY][1], 'Fewest first on the first click, as WordPress.');

        ob_start();
        $GLOBALS['mode'] = 'list';
        $table->single_row(get_post($postId));
        $row = (string) ob_get_clean();

        $this->assertStringContainsString('quelora-comments column-quelora-comments', $row);
        $this->assertStringContainsString('data-colname="Comments"', $row);
        $this->assertStringContainsString('<span aria-hidden="true" class="comment-count-approved">3</span>', $row);
        $this->assertStringNotContainsString('edit-comments.php', $row);
        $this->assertStringContainsString(
            '.fixed .column-quelora-comments{width:5.5em;text-align:start}',
            implode('', (array) wp_styles()->get_data('list-tables', 'after')),
            'WordPress\'s width for the column.'
        );
    }

    public function test_other_types_and_the_original_plugin_keep_wordpress_column(): void
    {
        update_option(OptionNames::POST_TYPES, ['post']);
        $this->buildCounts();
        $this->buildColumn();

        $this->assertTrue($this->column->handles('post'));
        $this->assertFalse($this->column->handles('page'));
        $this->assertFalse($this->column->handles(''));

        $this->legacy = true;
        $this->assertFalse($this->column->handles('post'), 'The original plugin keeps the site (D43).');
    }

    public function test_a_moderator_gets_wordpress_bubble_linked_to_the_post_comments_in_the_admin_app(): void
    {
        $postId = $this->postWithComments(1234);

        $cell = $this->column->cell($postId);

        $url = admin_url('admin.php?page=quelora-comments&tab=posts&view=comments&post=' . $this->queloraId($postId));
        $this->assertSame(
            '<div class="post-com-count-wrapper column-comments">'
            . '<a class="post-com-count post-com-count-approved" href="' . esc_url($url) . '">'
            . '<span aria-hidden="true" class="comment-count-approved">1,234</span>'
            . '<span class="screen-reader-text">1,234 comments</span></a></div>',
            $cell
        );
    }

    public function test_a_user_who_may_not_moderate_sees_the_count_without_a_link(): void
    {
        $author = self::factory()->user->create(['role' => 'author']);
        wp_set_current_user($author);
        $postId = $this->postWithComments(1, ['post_author' => $author]);

        $cell = $this->column->cell($postId);

        $this->assertSame(
            '<div class="post-com-count-wrapper column-comments">'
            . '<span class="post-com-count post-com-count-approved">'
            . '<span aria-hidden="true" class="comment-count-approved">1</span>'
            . '<span class="screen-reader-text">1 comment</span></span></div>',
            $cell
        );
    }

    public function test_no_comments_is_a_dash_as_wordpress_prints_it(): void
    {
        $none = '<div class="post-com-count-wrapper column-comments"><span aria-hidden="true">&#8212;</span>'
            . '<span class="screen-reader-text">No comments</span></div>';

        $this->assertSame($none, $this->column->cell($this->postWithComments(0)));
        $this->assertSame($none, $this->column->cell(self::factory()->post->create(['post_status' => 'draft'])));
    }

    public function test_a_page_of_rows_costs_one_statement(): void
    {
        $ids = [];
        for ($i = 1; $i <= 6; ++$i) {
            $ids[] = $this->postWithComments($i);
        }
        $this->counts->onThePosts(array_map('get_post', $ids));
        $this->counts->fromCloud();

        $statements = $this->statementsOf(function () use ($ids): void {
            foreach ($ids as $postId) {
                $this->column->cell($postId);
            }
        });

        $this->assertCount(1, $statements, implode("\n", $statements));
        $this->assertStringContainsString('quelora_posts', $statements[0]);
        $this->assertStringContainsString('class="comment-count-approved">6</span>', $this->column->cell($ids[5]));
    }

    public function test_a_user_who_may_not_read_the_post_sees_nothing(): void
    {
        $postId = $this->postWithComments(0, ['post_password' => 'secret']);
        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));

        $this->assertSame('', $this->column->cell($postId));
    }

    public function test_the_list_sorts_by_quelora_count_in_both_directions(): void
    {
        $few = $this->postWithComments(1);
        $many = $this->postWithComments(9);
        $none = self::factory()->post->create(['post_status' => 'publish']);
        $some = $this->postWithComments(4);
        add_filter('posts_clauses', [$this->column, 'onPostsClauses'], 10, 2);

        $descending = $this->sorted([$few, $many, $none, $some], 'DESC');
        $ascending = $this->sorted([$few, $many, $none, $some], 'ASC');

        remove_filter('posts_clauses', [$this->column, 'onPostsClauses'], 10);
        $this->assertSame([$many, $some, $few, $none], $descending);
        $this->assertSame([$none, $few, $some, $many], $ascending);
    }

    public function test_cloud_mode_shows_the_snapshot_count_unlinked_and_does_not_sort(): void
    {
        $known = $this->postWithComments(3);
        $unknown = $this->postWithComments(3);
        $this->cloudMode();
        $this->snapshot($known, 7);

        $this->assertStringContainsString(
            '<span class="post-com-count post-com-count-approved">'
            . '<span aria-hidden="true" class="comment-count-approved">7</span>',
            $this->column->cell($known),
            'The snapshot\'s count, not a link: the admin app lists the cloud\'s posts.'
        );
        $this->assertStringContainsString('&#8212;', $this->column->cell($unknown), 'No snapshot: a dash.');
        $this->assertSame(
            ['title' => ['title', false]],
            $this->column->onSortableColumns(['title' => ['title', false], 'comments' => ['comment_count', false]])
        );
    }

    public function test_hiding_wordpress_column_hides_this_one(): void
    {
        $screen = WP_Screen::get('edit-post');

        $this->assertSame(['comments', CommentsColumn::KEY], $this->column->onHiddenColumns(['comments'], $screen));
        $this->assertSame(['author'], $this->column->onHiddenColumns(['author'], $screen));
    }

    /**
     * The posts in the order the list's own query sorts them by the column.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private function sorted(array $ids, string $order): array
    {
        $query = new WP_Query();
        $GLOBALS['wp_the_query'] = $query;
        $query->query([
            'post__in' => $ids,
            'orderby' => CommentsColumn::ORDERBY,
            'order' => $order,
            'fields' => 'ids',
            'posts_per_page' => 10,
        ]);

        return array_map('intval', $query->posts);
    }

    /**
     * The posts list of a type, as `edit.php` builds it after `load-edit.php`.
     */
    private function listTable(string $postType): WP_Posts_List_Table
    {
        set_current_screen('edit-' . $postType);
        $this->column->onLoad();
        $this->column->enqueueStyle();
        $table = _get_list_table('WP_Posts_List_Table', ['screen' => get_current_screen()]);
        $this->assertInstanceOf(WP_Posts_List_Table::class, $table);

        return $table;
    }

    private function buildColumn(): void
    {
        $this->column = new CommentsColumn($this->types, $this->counts, $this->local, fn (): bool => $this->legacy);
    }
}
