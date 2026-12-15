<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Frontend;

use Quelora\Comments\Frontend\CommentsNumber;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Integration\Domain\Posts\CommentCountsTestCase;
use WP_Query;

/**
 * The count themes show (`get_comments_number`, task 3.15, decision D139): Quelora's on the posts Quelora shows
 * comments on, WordPress's own elsewhere, one statement for a listing.
 */
final class CommentsNumberTest extends CommentCountsTestCase
{
    private CommentsNumber $number;

    private bool $legacy = false;

    public function set_up(): void
    {
        parent::set_up();
        $this->buildNumber();
    }

    public function test_a_post_with_open_comments_shows_quelora_count(): void
    {
        $postId = $this->postWithComments(4);
        $this->nativeComment($postId);

        $this->assertSame(4, $this->number->onCommentsNumber('1', $postId));
        $this->assertSame(0, $this->number->onCommentsNumber('1', $this->postWithComments(0)), 'None yet in Quelora.');
    }

    public function test_closed_comments_keep_wordpress_count_until_quelora_has_comments(): void
    {
        $closed = $this->postWithComments(0, ['comment_status' => 'closed']);
        $discussed = $this->postWithComments(3, ['comment_status' => 'closed']);

        $this->assertSame('2', $this->number->onCommentsNumber('2', $closed), 'WordPress\'s template shows there.');
        $this->assertSame(3, $this->number->onCommentsNumber('2', $discussed), 'Quelora keeps the discussion visible.');
    }

    public function test_other_types_and_the_original_plugin_keep_wordpress_count(): void
    {
        update_option(OptionNames::POST_TYPES, ['post']);
        $this->buildCounts();
        $this->buildNumber();
        $page = $this->postWithComments(0, ['post_type' => 'page']);
        $post = $this->postWithComments(5);

        $this->assertSame('1', $this->number->onCommentsNumber('1', $page));
        $this->assertSame('1', $this->number->onCommentsNumber('1', 0));
        $this->assertSame('1', $this->number->onCommentsNumber('1', 'nothing'));
        $this->legacy = true;
        $this->assertSame('1', $this->number->onCommentsNumber('1', $post), 'The original plugin keeps the site.');
    }

    public function test_a_listing_reads_the_counts_of_its_posts_in_one_statement(): void
    {
        $ids = [$this->postWithComments(1), $this->postWithComments(2), $this->postWithComments(3)];
        add_filter('the_posts', [$this->counts, 'onThePosts']);
        $query = new WP_Query(['post__in' => $ids, 'orderby' => 'post__in']);
        remove_filter('the_posts', [$this->counts, 'onThePosts']);
        $this->counts->fromCloud();

        $numbers = [];
        $statements = $this->statementsOf(function () use ($query, &$numbers): void {
            foreach ($query->posts as $post) {
                $numbers[] = $this->number->onCommentsNumber('0', $post->ID);
            }
        });

        $this->assertSame([1, 2, 3], $numbers);
        $this->assertCount(1, $statements);
    }

    public function test_cloud_mode_shows_the_snapshot_count_or_wordpress_own(): void
    {
        $known = $this->postWithComments(3);
        $unknown = $this->postWithComments(3);
        $this->cloudMode();
        $this->snapshot($known, 11);

        $this->assertSame(11, $this->number->onCommentsNumber('0', $known));
        $this->assertSame('0', $this->number->onCommentsNumber('0', $unknown), 'No snapshot, no cloud call: as is.');
    }

    public function test_the_plugin_filters_what_themes_read(): void
    {
        $postId = $this->postWithComments(6);

        $this->assertSame(6, get_comments_number($postId));
    }

    private function nativeComment(int $postId): void
    {
        self::factory()->comment->create(['comment_post_ID' => $postId, 'comment_approved' => '1']);
    }

    private function buildNumber(): void
    {
        $this->number = new CommentsNumber($this->types, $this->counts, fn (): bool => $this->legacy);
    }
}
