<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Frontend;

use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;

/**
 * Which pages show Quelora: singular views of published posts of enabled types (D40) whose comments are open or
 * that already have Quelora comments.
 */
final class ActivePageTest extends FrontendTestCase
{
    public function test_a_post_with_open_comments_shows_quelora(): void
    {
        $postId = $this->publishedPost();

        $this->visit($postId);

        $this->assertSame($postId, $this->page->post()?->ID);
        $this->assertTrue($this->page->isActiveFor($postId));
        $this->assertFalse($this->page->isActiveFor($postId + 1));
    }

    public function test_pages_are_enabled_by_default(): void
    {
        $pageId = $this->publishedPost(['post_type' => 'page']);

        $this->visit($pageId);

        $this->assertSame($pageId, $this->page->post()?->ID);
    }

    public function test_a_disabled_post_type_does_not(): void
    {
        update_option(OptionNames::POST_TYPES, ['post']);
        $pageId = $this->publishedPost(['post_type' => 'page']);

        $this->visit($pageId);

        $this->assertNull($this->page->post());
    }

    public function test_closed_comments_without_quelora_comments_do_not(): void
    {
        $postId = $this->publishedPost(['comment_status' => 'closed']);

        $this->visit($postId);

        $this->assertNull($this->page->post());
    }

    public function test_closed_comments_keep_an_existing_discussion_visible(): void
    {
        $postId = $this->publishedPost(['comment_status' => 'closed']);
        $record = $this->posts()->findByEntity(EntityId::fromPostId($postId));
        $this->assertNotNull($record);
        $this->posts()->incrementComment($record->id);

        $this->visit($postId);

        $this->assertSame($postId, $this->page->post()?->ID);
    }

    public function test_a_password_protected_post_does_not(): void
    {
        $postId = $this->publishedPost(['post_password' => 'secret']);

        $this->visit($postId);

        $this->assertNull($this->page->post());
    }

    public function test_listings_do_not(): void
    {
        $this->publishedPost();

        $this->go_to(home_url('/'));

        $this->assertNull($this->page->post());
    }

    public function test_the_original_plugin_keeps_the_page_while_it_is_active(): void
    {
        $postId = $this->publishedPost();
        $this->build(static fn (): bool => true);

        $this->visit($postId);

        $this->assertNull($this->page->post());
    }
}
