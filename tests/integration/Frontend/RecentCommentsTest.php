<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Frontend;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Quelora\Comments\Frontend\AnchorPlacement;
use Quelora\Comments\Frontend\RecentComments;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryPersistentCache;

/**
 * The server-rendered list of a post's latest comments (stage 4.7): what a crawler or a reader without JavaScript gets
 * in the page, as text, under the same rules as the guest thread of the public API.
 */
final class RecentCommentsTest extends FrontendTestCase
{
    private const LIST_XPATH = '//section[@class="quelora-recent-comments"]';

    public function tear_down(): void
    {
        remove_all_filters(RecentComments::COUNT_FILTER);
        delete_option(OptionNames::POST_CONFIG);
        parent::tear_down();
    }

    public function test_a_crawler_reads_the_latest_comments_as_escaped_text(): void
    {
        $postId = $this->publishedPost();
        $post = $this->record($postId);
        $userId = self::factory()->user->create(['user_email' => 'dana-fixture@example.test']);
        $author = $this->makeProfile('Dana', $userId);
        // Stored around the profile routes, which allow letters and digits only.
        $this->db()->update($this->tables->name('quelora_profiles'), ['name' => '<i>Dana</i>'], ['_id' => $author->id]);
        $markup = "<script>window.__qlSeo=1</script> & <b>bold</b> a < b\nSecond line";
        $this->storeComment($post, $author, 'An older comment');
        $this->storeComment($post, $author, $markup);

        $html = $this->render($postId);

        $permalink = (string) get_permalink($postId);
        $this->assertStringContainsString(
            '<span class="ql-deterministic" data-entity="post-' . $postId . '" data-href="' . esc_url($permalink)
            . '"></span><section class="quelora-recent-comments">',
            $html,
            'Inside the anchor, after the marker the widget draws its bar before.'
        );
        $this->assertStringNotContainsString('<script>window.__qlSeo', $html);
        $this->assertStringNotContainsString('<b>bold', $html);
        $this->assertStringNotContainsString('<i>Dana', $html);
        $this->assertStringContainsString(
            '&lt;script&gt;window.__qlSeo=1&lt;/script&gt; &amp; &lt;b&gt;bold&lt;/b&gt; a &lt; b<br>' . "\n"
            . 'Second line',
            $html
        );
        $this->assertStringNotContainsString('dana-fixture', $html, 'No e-mail address.');

        [$xpath, $list] = $this->parse($html);
        $this->assertSame(0, $xpath->query('.//script|.//b|.//i', $list)->length, 'Markup is text, not elements.');
        $this->assertSame(['2 comments'], $this->text($xpath, './/h2', $list));
        $this->assertSame(['<i>Dana</i>', '<i>Dana</i>'], $this->text($xpath, self::part('author'), $list));
        $this->assertSame(
            [$markup, 'An older comment'],
            $this->text($xpath, self::part('text'), $list),
            'Newest first, each as written.'
        );
        $this->assertMatchesRegularExpression(
            '/<time datetime="2026-12-05T00:00:0\d\+00:00">December 5, 2026<\/time>/',
            $html
        );
        $this->assertSame(
            [$permalink . '#QUELORA-E-' . $post->entity],
            $this->attributes($xpath, './/a', 'href', $list),
            'The link opens the post\'s comments in the widget.'
        );
        $this->assertSame(1, $xpath->query('.//noscript', $list)->length);
    }

    public function test_the_list_holds_what_the_guest_thread_shows(): void
    {
        $postId = $this->publishedPost();
        $post = $this->record($postId);
        $member = $this->makeProfile('MemberOne');
        $banned = $this->makeProfile('MemberTwo');
        $kept = $this->storeComment($post, $member, 'A visible comment');
        $hidden = $this->storeComment($post, $member, 'A hidden comment');
        $parent = $this->storeComment($post, $member, 'A removed comment with a reply');
        $this->storeComment($post, $member, 'The reply', $parent);
        $byBanned = $this->storeComment($post, $banned, 'Written before the ban');
        $this->comments()->hide($hidden->id);
        $this->comments()->hide($parent->id);
        $this->profiles()->setBanned($banned->id, true);

        $html = $this->recentComments()->html($postId, (string) get_permalink($postId));

        [$xpath, $list] = $this->parse($html);
        $this->assertSame(
            [$byBanned->text, $kept->text],
            $this->text($xpath, self::part('text'), $list),
            'Top-level, visible, newest first; a ban stops writes only.'
        );
        $this->assertStringNotContainsString('This comment was removed.', $html, 'No placeholder.');
    }

    public function test_ten_comments_are_listed_unless_the_filter_says_otherwise(): void
    {
        $postId = $this->publishedPost();
        $post = $this->record($postId);
        $member = $this->makeProfile('Member');
        for ($i = 0; $i < RecentComments::MAX_COUNT + 1; $i++) {
            $this->storeComment($post, $member, 'Comment ' . $i);
        }
        $permalink = (string) get_permalink($postId);

        $this->assertSame(
            RecentComments::DEFAULT_COUNT,
            $this->countItems($this->recentComments()->html($postId, $permalink))
        );

        add_filter(RecentComments::COUNT_FILTER, static fn (): int => 3);
        $this->assertSame(3, $this->countItems($this->recentComments()->html($postId, $permalink)));

        add_filter(RecentComments::COUNT_FILTER, static fn (): int => 100, 11);
        $this->assertSame(
            RecentComments::MAX_COUNT,
            $this->countItems($this->recentComments()->html($postId, $permalink)),
            'At most one page of the thread.'
        );

        add_filter(RecentComments::COUNT_FILTER, '__return_zero', 12);
        $this->assertSame('', $this->recentComments()->html($postId, $permalink), '0 turns the list off.');
    }

    public function test_nothing_for_a_post_the_api_does_not_serve(): void
    {
        $member = $this->makeProfile('Member');
        $locked = $this->publishedPost(['post_password' => 'secret']);
        $private = $this->publishedPost();
        $trashed = $this->publishedPost();
        foreach ([$locked, $private, $trashed] as $postId) {
            $this->storeComment($this->record($postId), $member, 'Comment on ' . $postId);
        }
        wp_update_post(['ID' => $private, 'post_status' => 'private']);
        $this->posts()->moveToTrash($this->record($trashed)->id, null);

        foreach ([$locked, $private, $trashed] as $postId) {
            $this->assertSame('', $this->recentComments()->html($postId, (string) get_permalink($postId)));
            $this->assertStringNotContainsString('Comment on ' . $postId, $this->render($postId));
        }
    }

    public function test_nothing_where_the_widget_does_not_open_the_comments(): void
    {
        $member = $this->makeProfile('Member');
        $notPublic = $this->publishedPost();
        $noComments = $this->publishedPost();
        foreach ([$notPublic, $noComments] as $postId) {
            $this->storeComment($this->record($postId), $member, 'Comment on ' . $postId);
        }
        $this->posts()->updateFromForm($this->record($notPublic)->id, ['visibility' => 'private'], []);
        $this->posts()->updateFromForm(
            $this->record($noComments)->id,
            ['interaction' => ['allow_comments' => false]],
            []
        );

        foreach ([$notPublic, $noComments] as $postId) {
            $this->assertSame('', $this->recentComments()->html($postId, (string) get_permalink($postId)));
        }

        $siteWide = $this->publishedPost();
        $this->storeComment($this->record($siteWide), $member, 'Comment on ' . $siteWide);
        $permalink = (string) get_permalink($siteWide);
        $this->assertNotSame('', $this->recentComments()->html($siteWide, $permalink));
        update_option(
            OptionNames::POST_CONFIG,
            (string) wp_json_encode(['interaction' => ['allow_comments' => false]])
        );
        $this->assertSame(
            '',
            $this->recentComments()->html($siteWide, $permalink),
            'The site\'s post defaults apply.'
        );
    }

    public function test_closed_comments_keep_their_list(): void
    {
        $member = $this->makeProfile('Member');
        $closedInWordPress = $this->publishedPost(['comment_status' => 'closed']);
        $closedInQuelora = $this->publishedPost();
        foreach ([$closedInWordPress, $closedInQuelora] as $postId) {
            $this->storeComment($this->record($postId), $member, 'Comment on ' . $postId);
        }
        $this->posts()->updateFromForm($this->record($closedInQuelora)->id, ['comment_status' => 'closed'], []);

        foreach ([$closedInWordPress, $closedInQuelora] as $postId) {
            $this->assertStringContainsString('Comment on ' . $postId, $this->render($postId));
        }
    }

    public function test_every_visitor_gets_the_same_list(): void
    {
        $postId = $this->publishedPost();
        $userId = self::factory()->user->create(['role' => 'subscriber']);
        $this->storeComment($this->record($postId), $this->makeProfile('Member', $userId), 'Same for everyone');

        wp_set_current_user(0);
        $anonymous = $this->render($postId);
        wp_set_current_user($userId);
        $member = $this->render($postId);

        $this->assertStringContainsString('Same for everyone', $anonymous);
        $this->assertSame($anonymous, $member);
    }

    public function test_the_list_is_the_cached_guest_thread_and_follows_its_invalidation(): void
    {
        $postId = $this->publishedPost();
        $post = $this->record($postId);
        $member = $this->makeProfile('Member');
        $this->storeComment($post, $member, 'First comment');
        $cache = new CacheService(new InMemoryPersistentCache($this->clock));
        $permalink = (string) get_permalink($postId);
        $this->recentComments(null, $cache)->html($postId, $permalink);

        // Written around the comment routes: nothing bumps the post's version, so the cached page is still served.
        $this->storeComment($post, $member, 'Second comment');
        $cached = $this->recentComments(null, $cache)->html($postId, $permalink);
        $this->assertStringContainsString('First comment', $cached);
        $this->assertStringNotContainsString('Second comment', $cached);

        // What every write of the public and admin routes does.
        $cache->bump(CacheService::post($post->id));
        $this->assertStringContainsString(
            'Second comment',
            $this->recentComments(null, $cache)->html($postId, $permalink)
        );
    }

    public function test_the_page_style_hides_the_list_where_the_widget_runs(): void
    {
        $style = AnchorPlacement::style();

        $this->assertStringContainsString('@media (scripting:enabled){.quelora-recent-comments{display:none}}', $style);
        $this->assertStringContainsString('.ql-interaction~.quelora-recent-comments{display:none}', $style);
        $this->assertStringContainsString(
            '@media (scripting:none){.quelora-recent-comments__more{display:none}}',
            $style
        );
    }

    /**
     * The Quelora post the plugin provisioned for a WordPress post.
     */
    private function record(int $postId): PostRecord
    {
        $record = $this->posts()->findByEntity(EntityId::fromPostId($postId));
        $this->assertNotNull($record);

        return $record;
    }

    /**
     * Stores a comment with the given text, newer than the ones before it.
     */
    private function storeComment(
        PostRecord $post,
        ProfileRecord $author,
        string $text,
        ?CommentRecord $parent = null
    ): CommentRecord {
        $comment = $this->newComment($post, $author, $parent);
        $comment->text = $text;
        $this->comments()->insert($comment);
        $this->clock->advance(1000);

        return $comment;
    }

    /**
     * Parses a page as a browser would and finds the list in it.
     *
     * @return array{0: DOMXPath, 1: DOMElement}
     */
    private function parse(string $html): array
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // HTML5 elements (section, time) are unknown to libxml's HTML 4 parser, which still builds them.
        $document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($document);
        $found = $xpath->query(self::LIST_XPATH)->item(0);
        $this->assertInstanceOf(DOMElement::class, $found, 'The list is in the page.');

        return [$xpath, $found];
    }

    /**
     * The expression of a part of each comment of the list (`author`, `text`).
     */
    private static function part(string $name): string
    {
        return './/*[@class="' . RecentComments::CSS_CLASS . '__' . $name . '"]';
    }

    /**
     * The comments in a list's markup.
     */
    private function countItems(string $html): int
    {
        return substr_count($html, '<li class="quelora-recent-comments__comment">');
    }

    /**
     * Text of the elements an expression finds.
     *
     * @return list<string>
     */
    private function text(DOMXPath $xpath, string $expression, DOMElement $context): array
    {
        $texts = [];
        foreach ($xpath->query($expression, $context) as $node) {
            $texts[] = $node->textContent;
        }

        return $texts;
    }

    /**
     * An attribute of the elements an expression finds.
     *
     * @return list<string>
     */
    private function attributes(DOMXPath $xpath, string $expression, string $name, DOMElement $context): array
    {
        $values = [];
        foreach ($xpath->query($expression, $context) as $node) {
            $values[] = $node instanceof DOMElement ? $node->getAttribute($name) : '';
        }

        return $values;
    }
}
