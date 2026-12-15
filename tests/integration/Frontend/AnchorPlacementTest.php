<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Frontend;

use Quelora\Comments\Frontend\AnchorPlacement;
use Quelora\Comments\Infrastructure\Id\EntityId;
use WP_Block;

/**
 * The anchor after the content or in the comments area, once per post, and WordPress's comments replaced.
 */
final class AnchorPlacementTest extends FrontendTestCase
{
    public function test_the_anchor_follows_the_content_of_the_active_post(): void
    {
        $postId = $this->publishedPost();
        $this->visit($postId);

        $content = $this->anchors->onContent('<p>Body</p>');

        $this->assertSame('<p>Body</p>' . $this->anchor($postId), $content);
        $this->assertSame('<p>Body</p>', $this->anchors->onContent('<p>Body</p>'), 'One anchor per post.');
    }

    public function test_the_anchor_is_deterministic_markup(): void
    {
        $this->assertSame(
            '<div data-entity-anchor="post-42" class="quelora-interaction-node">'
            . '<span class="ql-deterministic" data-entity="post-42" data-href="https://example.test/?p=42&#038;a=1">'
            . '</span></div>',
            AnchorPlacement::markup(42, 'https://example.test/?p=42&a=1')
        );
    }

    public function test_the_page_container_wraps_the_list_with_escaped_attributes(): void
    {
        $this->assertSame(
            '<div data-entity-anchor="post-42" class="quelora-interaction-node">'
            . '<span class="ql-deterministic" data-entity="post-42" data-href="https://example.test/?p=42"></span>'
            . '<div class="quelora-inline-thread" data-quelora-inline-thread="post-42"><section>list</section></div>'
            . '</div>',
            AnchorPlacement::markup(42, 'https://example.test/?p=42', '<section>list</section>', true)
        );
        $this->assertStringContainsString(
            '<div class="quelora-inline-thread" data-quelora-inline-thread="post-7"></div></div>',
            AnchorPlacement::markup(7, 'https://example.test/?p=7', '', true),
            'Printed empty when there is no list.'
        );
    }

    public function test_the_active_post_gets_the_page_container_only_with_the_setting_on(): void
    {
        $postId = $this->publishedPost();
        $this->visit($postId);
        $this->assertSame('<p>Body</p>' . $this->anchor($postId), $this->anchors->onContent('<p>Body</p>'), 'Off.');

        $this->setThreadDisplay('inline_desktop');
        $this->build();
        $this->visit($postId);
        $content = $this->anchors->onContent('<p>Body</p>');

        $this->assertSame(
            '<p>Body</p>' . AnchorPlacement::markup($postId, (string) get_permalink($postId), '', true),
            $content,
            'An empty container: the post has no comments yet.'
        );
        $this->assertSame(1, substr_count($content, 'data-quelora-inline-thread="post-' . $postId . '"'));
    }

    public function test_the_page_container_holds_the_server_rendered_list(): void
    {
        $this->setThreadDisplay('inline_desktop');
        $postId = $this->publishedPost();
        $record = $this->posts()->findByEntity(EntityId::fromPostId($postId));
        $this->assertNotNull($record);
        $this->makeComment($record, $this->makeProfile('Member'));

        $html = $this->render($postId);

        $this->assertMatchesRegularExpression(
            '#<div class="quelora-inline-thread" data-quelora-inline-thread="post-' . $postId . '">'
            . '<section class="quelora-recent-comments">.*</section></div></div>#s',
            $html
        );
    }

    public function test_the_comments_area_is_printed_through_its_allow_list_unchanged(): void
    {
        $this->setThreadDisplay('inline_desktop');
        $postId = $this->publishedPost();
        $record = $this->posts()->findByEntity(EntityId::fromPostId($postId));
        $this->assertNotNull($record);
        $comment = $this->newComment($record, $this->makeProfile('Member'));
        $comment->text = "<b>Bold</b> & a < b\nSecond line";
        $this->comments()->insert($comment);
        $this->build();
        $this->visit($postId);
        $permalink = (string) get_permalink($postId);
        $list = $this->recentComments()->html($postId, $permalink);
        $expected = AnchorPlacement::markup($postId, $permalink, $list, true);

        $printed = $this->commentsArea();

        $this->assertStringContainsString('<section class="quelora-recent-comments">', $expected);
        $this->assertStringContainsString('<noscript>', $expected);
        $this->assertSame($expected, $printed, 'wp_kses() with ALLOWED_HTML keeps every tag and attribute it prints.');
    }

    public function test_the_page_style_hides_the_list_only_at_mobile_widths_with_the_setting_on(): void
    {
        $style = AnchorPlacement::style(true);

        $this->assertStringContainsString(
            '@media (scripting:enabled) and (max-width:768px){.quelora-recent-comments{display:none}}',
            $style
        );
        $this->assertStringContainsString(
            '@media (max-width:768px){.ql-interaction~.quelora-inline-thread .quelora-recent-comments{display:none}}',
            $style
        );
        $this->assertStringContainsString(
            '@media (scripting:none){.quelora-recent-comments__more{display:none}}',
            $style
        );
        $this->assertStringContainsString(
            '@media (scripting:enabled) and (min-width:769px){.quelora-inline-thread{min-height:'
            . AnchorPlacement::INLINE_MIN_HEIGHT . 'px}}',
            $style
        );
        $this->assertStringContainsString('.quelora-inline-thread{display:flow-root}', $style);
        $this->assertStringContainsString('.quelora-inline-thread>[hidden]{display:none}', $style);
        $this->assertStringNotContainsString('@media (scripting:enabled){', $style, 'Never hidden at every width.');
        $this->assertSame(AnchorPlacement::style(), AnchorPlacement::style(false), 'Off: the rules of before.');

        $GLOBALS['wp_styles'] = null;
        $this->setThreadDisplay('inline_desktop');
        $this->build();
        $this->visit($this->publishedPost());
        $this->anchors->onEnqueueScripts();
        $this->assertSame([$style], wp_styles()->get_data(AnchorPlacement::STYLE_HANDLE, 'after'));
    }

    public function test_the_comments_area_holds_the_anchor_when_the_content_did_not(): void
    {
        $postId = $this->publishedPost();
        $this->visit($postId);

        $this->assertSame('/path/to/comments.php', $this->anchors->onCommentsTemplate('/theme/comments.php'));
        $this->assertSame($this->anchor($postId), $this->commentsArea());
    }

    public function test_the_comments_area_stays_empty_after_the_content_anchor(): void
    {
        $postId = $this->publishedPost();
        $this->visit($postId);
        $this->anchors->onContent('<p>Body</p>');

        $this->assertSame('', $this->commentsArea());
    }

    public function test_content_outside_the_main_loop_is_left_alone(): void
    {
        $postId = $this->publishedPost();
        $this->go_to((string) get_permalink($postId));

        $this->assertSame('<p>Body</p>', $this->anchors->onContent('<p>Body</p>'));
    }

    public function test_other_posts_keep_their_comments(): void
    {
        $postId = $this->publishedPost(['comment_status' => 'closed']);
        $this->visit($postId);

        $this->assertSame('<p>Body</p>', $this->anchors->onContent('<p>Body</p>'));
        $this->assertSame('/theme/comments.php', $this->anchors->onCommentsTemplate('/theme/comments.php'));
        $this->assertSame('<div>native</div>', $this->anchors->onCommentsBlock('<div>native</div>'));
        $this->assertSame('<form></form>', $this->anchors->onCommentsFormBlock('<form></form>'));
    }

    public function test_block_themes_get_the_anchor_in_the_comments_block(): void
    {
        $postId = $this->publishedPost();
        $this->visit($postId);
        $block = new WP_Block(['blockName' => 'core/comments'], ['postId' => $postId]);

        $this->assertSame(
            $this->anchor($postId),
            $this->anchors->onCommentsBlock('<div class="wp-block-comments">native</div>', [], $block)
        );
        $this->assertSame('', $this->anchors->onCommentsFormBlock('<form></form>', [], $block));
    }

    public function test_the_legacy_comments_block_keeps_the_template_output(): void
    {
        $postId = $this->publishedPost();
        $this->visit($postId);
        $rendered = '<div class="wp-block-comments">' . $this->commentsArea() . '</div>';

        $this->assertSame($rendered, $this->anchors->onCommentsBlock($rendered));
    }

    public function test_the_plugin_template_prints_the_anchor(): void
    {
        $postId = $this->publishedPost();
        $this->visit($postId);
        // Only this test's instance: the plugin's own one listens too.
        remove_all_actions(AnchorPlacement::COMMENTS_AREA_ACTION);
        add_action(AnchorPlacement::COMMENTS_AREA_ACTION, [$this->anchors, 'renderCommentsArea']);

        ob_start();
        require QUELORA_COMMENTS_DIR . 'src/Frontend/templates/comments.php';
        $output = (string) ob_get_clean();

        $this->assertSame($this->anchor($postId), $output);
    }

    public function test_the_anchor_reserves_the_height_of_the_bar(): void
    {
        $GLOBALS['wp_styles'] = null;
        $postId = $this->publishedPost();
        $this->visit($postId);

        $this->anchors->onEnqueueScripts();

        $this->assertTrue(wp_style_is(AnchorPlacement::STYLE_HANDLE));
        $this->assertSame(
            [AnchorPlacement::style()],
            wp_styles()->get_data(AnchorPlacement::STYLE_HANDLE, 'after')
        );
        ob_start();
        wp_print_styles(AnchorPlacement::STYLE_HANDLE);
        $printed = (string) ob_get_clean();
        $this->assertStringContainsString('.quelora-interaction-node{min-height:24px}', $printed);
        $this->assertStringNotContainsString('<link', $printed, 'Inline: no request.');
    }

    public function test_a_page_without_quelora_gets_no_style(): void
    {
        $GLOBALS['wp_styles'] = null;
        $postId = $this->publishedPost(['comment_status' => 'closed']);
        $this->visit($postId);

        $this->anchors->onEnqueueScripts();

        $this->assertFalse(wp_style_is(AnchorPlacement::STYLE_HANDLE));
    }

    private function anchor(int $postId): string
    {
        return AnchorPlacement::markup($postId, (string) get_permalink($postId));
    }

    private function commentsArea(): string
    {
        ob_start();
        $this->anchors->renderCommentsArea();

        return (string) ob_get_clean();
    }
}
