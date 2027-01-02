<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Admin;

use Quelora\Comments\Admin\Status\ClosedComments;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_UnitTestCase;

/**
 * When the admin app says that WordPress keeps comments closed: the plugin is set up and the site shows nothing.
 */
final class ClosedCommentsTest extends WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        foreach (get_posts(['post_type' => ['post', 'page'], 'numberposts' => -1, 'post_status' => 'any']) as $post) {
            wp_delete_post($post->ID, true);
        }
        update_option('default_comment_status', 'open');
        update_option('close_comments_for_old_posts', '');
    }

    public function test_a_site_that_takes_comments_says_nothing(): void
    {
        $this->assertNull($this->closed(), 'No post yet, and new posts take comments.');

        self::factory()->post->create_many(3, ['comment_status' => 'closed']);
        self::factory()->post->create(['comment_status' => 'open']);
        $this->assertNull($this->closed(), 'Comments are closed on some posts only.');

        update_option('default_comment_status', 'closed');
        $this->assertNull($this->closed(), 'Opened post by post.');
    }

    public function test_it_says_what_is_closed_and_where_to_open_it(): void
    {
        update_option('default_comment_status', 'closed');
        $this->assertSame([true, false], $this->what(), 'No post yet.');

        self::factory()->post->create(['comment_status' => 'closed']);
        $this->assertSame([true, true], $this->what());

        update_option('default_comment_status', 'open');
        $this->assertSame([false, true], $this->what());
        $closed = $this->closed();
        $this->assertSame(admin_url('options-discussion.php'), $closed['settingsUrl'] ?? null);
        $this->assertSame(admin_url('edit.php'), $closed['postsUrl'] ?? null);
    }

    public function test_only_the_newest_posts_count(): void
    {
        self::factory()->post->create(['comment_status' => 'open', 'post_date' => '2020-01-01 10:00:00']);
        self::factory()->post->create_many(ClosedComments::LATEST, ['comment_status' => 'closed']);

        $this->assertSame([false, true], $this->what());
    }

    public function test_a_draft_or_private_post_does_not_count(): void
    {
        self::factory()->post->create(['comment_status' => 'closed']);
        self::factory()->post->create(['comment_status' => 'open', 'post_status' => 'draft']);
        self::factory()->post->create(['comment_status' => 'open', 'post_status' => 'private']);

        $this->assertSame([false, true], $this->what());
    }

    public function test_pages_are_closed_by_default_and_say_nothing_unless_they_are_the_only_type(): void
    {
        self::factory()->post->create(['post_type' => 'page', 'comment_status' => 'closed']);
        $this->assertNull($this->closed());

        update_option(OptionNames::POST_TYPES, ['page']);
        update_option('default_comment_status', 'closed');
        $this->assertSame([false, true], $this->what(), 'The discussion setting does not reach pages.');
        $this->assertSame(admin_url('edit.php?post_type=page'), $this->closed()['postsUrl'] ?? null);

        update_option(OptionNames::POST_TYPES, []);
        $this->assertNull($this->closed(), 'Quelora is turned off for every type, in its own settings.');
    }

    public function test_an_open_page_is_enough(): void
    {
        self::factory()->post->create(['comment_status' => 'closed']);
        self::factory()->post->create(['post_type' => 'page', 'comment_status' => 'open']);

        $this->assertNull($this->closed());
    }

    public function test_posts_closed_for_their_age_are_a_choice_of_the_site(): void
    {
        update_option('close_comments_for_old_posts', '1');
        update_option('close_comments_days_old', '14');
        $old = ['post_date' => '2020-01-01 10:00:00', 'post_date_gmt' => '2020-01-01 10:00:00'];
        $post = self::factory()->post->create(['comment_status' => 'open'] + $old);
        $this->assertNull($this->closed());

        wp_update_post(['ID' => $post, 'comment_status' => 'closed']);
        $this->assertSame([false, true], $this->what());
    }

    public function test_a_plugin_that_closes_comments_everywhere_counts(): void
    {
        self::factory()->post->create(['comment_status' => 'open']);
        add_filter('comments_open', '__return_false');

        $this->assertSame([false, true], $this->what());
    }

    /**
     * @return array{newPosts: bool, published: bool, settingsUrl: string, postsUrl: string}|null
     */
    private function closed(): ?array
    {
        return (new ClosedComments(EnabledPostTypes::ofSite(new WordPressOptionStore())))->current();
    }

    /**
     * Whether new posts and the published ones are closed.
     *
     * @return array{0: bool, 1: bool}|null
     */
    private function what(): ?array
    {
        $closed = $this->closed();

        return null === $closed ? null : [$closed['newPosts'], $closed['published']];
    }
}
