<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Frontend;

use Quelora\Comments\Frontend\AnchorPlacement;
use Quelora\Comments\Frontend\RecentComments;
use Quelora\Comments\Infrastructure\Id\EntityId;
use WP_Block;

/**
 * Counters in listings (decision D37): the blog home, archives and search results print each listed post's anchor,
 * and the configuration and loader once, the same for every visitor (decision D3).
 */
final class ListingTest extends FrontendTestCase
{
    public function test_the_home_prints_an_anchor_after_each_listed_post(): void
    {
        $first = $this->publishedPost(['post_date' => '2026-12-01 10:00:00']);
        $second = $this->publishedPost(['post_date' => '2026-12-02 10:00:00']);

        $html = $this->renderListing(home_url('/'));

        $this->assertStringContainsString('<p>Body ' . $second . '</p>' . $this->anchor($second), $html);
        $this->assertStringContainsString('<p>Body ' . $first . '</p>' . $this->anchor($first), $html);
        $this->assertSame(2, substr_count($html, 'data-entity-anchor='));
        $this->assertMatchesRegularExpression('/<script[^>]* id="quelora-comments-loader-js-before"/', $html);
        $this->assertMatchesRegularExpression('/<script[^>]* id="quelora-comments-loader-js"/', $html);
        // Printed once; the loader also reads it.
        $this->assertSame(1, substr_count($html, 'window.QUELORA_CONFIG = '));
    }

    public function test_posts_their_own_page_would_not_show_quelora_get_no_anchor(): void
    {
        $open = $this->publishedPost();
        $closed = $this->publishedPost(['comment_status' => 'closed']);
        $locked = $this->publishedPost(['post_password' => 'secret']);

        $html = $this->renderListing(home_url('/'));

        $this->assertStringContainsString($this->anchor($open), $html);
        $this->assertStringNotContainsString('data-entity-anchor="post-' . $closed . '"', $html);
        $this->assertStringNotContainsString('data-entity-anchor="post-' . $locked . '"', $html);
    }

    public function test_a_listed_post_gets_its_anchor_without_its_comments(): void
    {
        $postId = $this->publishedPost();
        $record = $this->posts()->findByEntity(EntityId::fromPostId($postId));
        $this->assertNotNull($record);
        $this->makeComment($record, $this->makeProfile('Member'));

        $html = $this->renderListing(home_url('/'));

        $this->assertStringContainsString($this->anchor($postId), $html);
        $this->assertStringNotContainsString(RecentComments::CSS_CLASS, $html);
    }

    public function test_a_listing_never_gets_the_container_of_the_thread_in_the_page(): void
    {
        $this->setThreadDisplay('inline_desktop');
        $postId = $this->publishedPost();

        $html = $this->renderListing(home_url('/'));

        $this->assertStringContainsString($this->anchor($postId), $html, 'The anchor as with the drawer (D146).');
        $this->assertStringNotContainsString('data-quelora-inline-thread', $html);
    }

    public function test_a_listing_without_listed_posts_gets_no_loader(): void
    {
        $this->publishedPost(['comment_status' => 'closed']);

        $html = $this->renderListing(home_url('/'));

        $this->assertStringNotContainsString('data-entity-anchor=', $html);
        $this->assertStringNotContainsString('quelora-comments-loader', $html);
    }

    public function test_archives_and_search_results_are_listings(): void
    {
        $category = self::factory()->category->create(['slug' => 'listed']);
        $postId = $this->publishedPost(['post_category' => [$category], 'post_title' => 'Findable listing post']);

        $archive = $this->renderListing((string) get_category_link($category));
        $search = $this->renderListing(home_url('/?s=Findable'));

        $this->assertStringContainsString($this->anchor($postId), $archive);
        $this->assertStringContainsString($this->anchor($postId), $search);
    }

    public function test_a_listing_page_gets_at_most_forty_anchors_the_first_in_page_order(): void
    {
        update_option('posts_per_page', 50);
        $ids = $this->postsNewestFirst(AnchorPlacement::MAX_LISTED + 2);

        $html = $this->renderListing(home_url('/'));

        $this->assertSame(40, AnchorPlacement::MAX_LISTED);
        $this->assertSame(AnchorPlacement::MAX_LISTED, substr_count($html, 'data-entity-anchor='));
        foreach (array_slice($ids, 0, AnchorPlacement::MAX_LISTED) as $postId) {
            $this->assertStringContainsString($this->anchor($postId), $html);
        }
        foreach (array_slice($ids, AnchorPlacement::MAX_LISTED) as $postId) {
            $this->assertStringContainsString('<p>Body ' . $postId . '</p>', $html, 'The post is still listed.');
            $this->assertStringNotContainsString('data-entity-anchor="post-' . $postId . '"', $html);
        }
        // Printed once; the loader also reads it.
        $this->assertSame(1, substr_count($html, 'window.QUELORA_CONFIG = '));
    }

    public function test_posts_without_an_anchor_do_not_count_towards_the_cap(): void
    {
        update_option('posts_per_page', 50);
        $ids = $this->postsNewestFirst(AnchorPlacement::MAX_LISTED + 1, static fn (int $i): array => 0 === $i % 10
            ? ['comment_status' => 'closed']
            : []);

        $html = $this->renderListing(home_url('/'));

        // Five closed posts (indexes 0, 10, 20, 30, 40) leave 36 eligible ones, all under the cap.
        $this->assertSame(AnchorPlacement::MAX_LISTED - 4, substr_count($html, 'data-entity-anchor='));
        $this->assertStringContainsString($this->anchor($ids[AnchorPlacement::MAX_LISTED - 1]), $html);
    }

    public function test_the_cap_applies_to_excerpts_and_post_excerpt_blocks_alike(): void
    {
        update_option('posts_per_page', 50);
        $this->postsNewestFirst(AnchorPlacement::MAX_LISTED + 1);
        $this->go_to(home_url('/'));
        $printed = 0;
        while (have_posts()) {
            the_post();
            $block = new WP_Block(['blockName' => 'core/post-excerpt'], ['postId' => get_the_ID()]);
            $html = 0 === get_the_ID() % 2
                ? $this->anchors->onExcerpt('<p>Excerpt</p>')
                : $this->anchors->onExcerptBlock('<div>x</div>', [], $block);
            $printed += substr_count((string) $html, 'data-entity-anchor=');
        }

        $this->assertSame(AnchorPlacement::MAX_LISTED, $printed);
    }

    public function test_feeds_are_not_listings(): void
    {
        $this->publishedPost();

        $this->go_to(get_feed_link());

        $this->assertFalse($this->page->isListing());
    }

    public function test_every_visitor_receives_the_same_listing(): void
    {
        $this->publishedPost();
        $userId = self::factory()->user->create(['role' => 'subscriber', 'user_login' => 'dora-fixture']);

        wp_set_current_user(0);
        $anonymous = $this->renderListing(home_url('/'));
        wp_set_current_user($userId);
        $member = $this->renderListing(home_url('/'));

        $this->assertSame($anonymous, $member);
        $this->assertStringNotContainsString('dora', $member);
    }

    public function test_classic_themes_get_the_anchor_after_the_excerpt(): void
    {
        $postId = $this->publishedPost();
        $this->go_to(home_url('/'));
        $this->assertTrue(have_posts());
        the_post();

        $this->assertSame('<p>Excerpt</p>' . $this->anchor($postId), $this->anchors->onExcerpt('<p>Excerpt</p>'));
        $this->assertSame('<p>Body</p>', $this->anchors->onContent('<p>Body</p>'), 'One anchor per post.');
    }

    public function test_block_themes_get_the_anchor_after_the_post_excerpt_block(): void
    {
        $postId = $this->publishedPost();
        $this->go_to(home_url('/'));
        the_post();
        $block = new WP_Block(['blockName' => 'core/post-excerpt'], ['postId' => $postId]);

        $this->assertSame(
            '<div class="wp-block-post-excerpt">x</div>' . $this->anchor($postId),
            $this->anchors->onExcerptBlock('<div class="wp-block-post-excerpt">x</div>', [], $block)
        );
    }

    public function test_an_excerpt_made_from_the_content_claims_no_anchor(): void
    {
        $postId = $this->publishedPost();
        $this->go_to(home_url('/'));
        the_post();
        $during = null;
        $probe = function (string $excerpt) use (&$during): string {
            $during = $this->anchors->onContent('<p>Body</p>');

            return $excerpt;
        };
        add_filter('get_the_excerpt', $probe);
        apply_filters('get_the_excerpt', '', get_post($postId));
        remove_filter('get_the_excerpt', $probe);

        $this->assertSame('<p>Body</p>', $during, 'wp_trim_excerpt() strips the markup it gets.');
        $this->assertSame('<p>Excerpt</p>' . $this->anchor($postId), $this->anchors->onExcerpt('<p>Excerpt</p>'));
    }

    public function test_the_excerpt_of_a_single_post_gets_no_anchor(): void
    {
        $postId = $this->publishedPost();
        $this->visit($postId);

        $this->assertSame('<p>Excerpt</p>', $this->anchors->onExcerpt('<p>Excerpt</p>'));
    }

    public function test_a_listing_reserves_the_height_of_the_bar(): void
    {
        $GLOBALS['wp_styles'] = null;
        $this->publishedPost();
        $this->go_to(home_url('/'));

        $this->anchors->onEnqueueScripts();

        $this->assertTrue(wp_style_is(AnchorPlacement::STYLE_HANDLE));
    }

    public function test_the_original_plugin_keeps_listings_while_it_is_active(): void
    {
        $this->publishedPost();
        $this->go_to(home_url('/'));
        $this->build(static fn (): bool => true);

        $this->assertFalse($this->page->isListing());
    }

    /**
     * What the plugin adds to a listing: each post's content with its anchor, then the footer.
     */
    private function renderListing(string $url): string
    {
        $this->build();
        $this->go_to($url);
        ob_start();
        while (have_posts()) {
            the_post();
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output captured by the test.
            echo $this->anchors->onContent('<p>Body ' . get_the_ID() . '</p>');
        }
        $body = (string) ob_get_clean();

        return $body . $this->footer();
    }

    /**
     * Published posts one minute apart, returned in the order the blog home lists them (newest first).
     *
     * @param (callable(int): array<string, mixed>)|null $args Extra wp_insert_post() arguments by index.
     * @return list<int>
     */
    private function postsNewestFirst(int $count, ?callable $args = null): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = $this->publishedPost(array_merge(
                ['post_date' => gmdate('Y-m-d H:i:s', strtotime('2026-11-01 10:00:00') - $i * 60)],
                null === $args ? [] : $args($i)
            ));
        }

        return $ids;
    }

    private function anchor(int $postId): string
    {
        return AnchorPlacement::markup($postId, (string) get_permalink($postId));
    }
}
