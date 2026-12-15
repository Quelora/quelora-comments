<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Domain\Posts;

use Quelora\Comments\Domain\Posts\CommentCount;
use Quelora\Comments\Infrastructure\Settings\OptionNames;

/**
 * The comment counts of the posts a request shows (task 3.15, decision D139): a page of posts costs one statement,
 * from the Quelora posts table in local mode and from the thread snapshots in cloud mode.
 */
final class CommentCountsTest extends CommentCountsTestCase
{
    public function test_a_page_of_posts_is_read_in_one_statement(): void
    {
        $ids = [$this->postWithComments(3), $this->postWithComments(0), $this->postWithComments(12)];
        $this->counts->onThePosts(array_map('get_post', $ids));
        // The site's mode, read on every request before this (the cloud hooks' check).
        $this->counts->fromCloud();

        $queries = $this->queriesOf(function () use ($ids): void {
            foreach ($ids as $postId) {
                $this->counts->find($postId);
            }
        });

        $this->assertSame(1, $queries);
        $this->assertEquals(new CommentCount(3, $this->queloraId($ids[0])), $this->counts->find($ids[0]));
        $this->assertEquals(new CommentCount(0, $this->queloraId($ids[1])), $this->counts->find($ids[1]));
        $this->assertEquals(new CommentCount(12, $this->queloraId($ids[2])), $this->counts->find($ids[2]));
        $this->assertSame(0, $this->queriesOf(fn () => $this->counts->find($ids[2])), 'Read once per request.');
    }

    public function test_posts_of_other_types_wait_for_no_batch(): void
    {
        $page = $this->postWithComments(0, ['post_type' => 'page']);
        update_option(OptionNames::POST_TYPES, ['post']);
        $this->buildCounts();
        $post = $this->postWithComments(2);
        $this->counts->fromCloud();

        $this->counts->onThePosts([get_post($page), get_post($post)]);

        $this->assertSame(1, $this->queriesOf(fn () => $this->counts->find($post)));
        $this->assertSame(1, $this->queriesOf(fn () => $this->counts->find($page)), 'Not in the batch: alone.');
    }

    public function test_a_post_without_an_active_quelora_post_has_no_comments_to_open(): void
    {
        $draft = self::factory()->post->create(['post_status' => 'draft']);
        $trashed = $this->postWithComments(5);
        $this->posts()->moveToTrash($this->queloraId($trashed), null);

        $this->assertEquals(new CommentCount(0), $this->counts->find($draft), 'Never stored: none.');
        $this->assertEquals(new CommentCount(0), $this->counts->find($trashed), 'Trashed in Quelora (D9): none shown.');
    }

    public function test_cloud_mode_reads_the_snapshots_together_and_never_the_frozen_tables(): void
    {
        $ids = [$this->postWithComments(3), $this->postWithComments(3), $this->postWithComments(3)];
        $this->cloudMode();
        $this->snapshot($ids[0], 8);
        $this->snapshot($ids[2], 0);
        wp_cache_flush();
        wp_load_alloptions();
        $this->counts->onThePosts(array_map('get_post', $ids));

        $statements = $this->statementsOf(function () use ($ids): void {
            foreach ($ids as $postId) {
                $this->counts->find($postId);
            }
        });

        $this->assertCount(1, $statements, 'One statement for the snapshots of the page.');
        $this->assertStringNotContainsString('quelora_posts', $statements[0], 'The local counters are frozen.');
        $this->assertEquals(new CommentCount(8), $this->counts->find($ids[0]), 'The cloud\'s count, not the local 3.');
        $this->assertNull($this->counts->find($ids[1]), 'No snapshot: unknown.');
        $this->assertEquals(new CommentCount(0), $this->counts->find($ids[2]));
    }
}
