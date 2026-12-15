<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Posts;

use Quelora\Comments\Tests\Contract\Harness\ContractResponse;

/**
 * `/posts/{entity}/thread`, `/replies` and `/nested` (specs/public-api.md §4.1-§4.3) against the golden fixtures,
 * on the site's own (not persistent) object cache; ThreadContractPersistentCacheTest runs the same cases on a
 * persistent one.
 *
 * One difference applies to every case: `rankingScore` is the hot score computed at query time (decision D26),
 * with the baseline of decision D90, instead of the stored 0 the recording shows; assertHotScores() checks it and
 * puts the 0 back.
 */
class ThreadContractTest extends PostsTestCase
{
    public function test_a_guest_gets_the_smart_thread_ranked_by_hot_score(): void
    {
        $this->assertRecorded('posts/thread-guest', function (ContractResponse $response): void {
            $list = $response->body->comments->list;
            // D26: COMMENT_ID (a like and two replies, 50 minutes old) outranks the newer COMMENT_ID_2 (no
            // engagement, 30 minutes old). The recording, with every stored score 0, fell back to `_id DESC`.
            // D90: COMMENT_ID_2 no longer scores 0; its baseline alone does not lift it over 20 minutes of age
            // against a like and two replies, so this order is the one D26 already gave.
            $this->assertSame([$this->vars['COMMENT_ID'], $this->vars['COMMENT_ID_2']], array_column($list, '_id'));
            $this->assertGreaterThan(0, $list[1]->rankingScore);
            $this->assertGreaterThan($list[1]->rankingScore, $list[0]->rankingScore);
            $this->assertHotScores($list);
            $response->body->comments->list = array_reverse($list);
            $response->body->comments->lastCommentId = $this->vars['COMMENT_ID'];
        });
    }

    public function test_a_user_gets_the_newest_thread(): void
    {
        $response = $this->assertRecorded('posts/thread-user', $this->withoutHotScores());

        $this->assertObjectNotHasProperty('authorLiked', $response->body, 'User 1 neither liked nor bookmarked it.');
    }

    public function test_the_cursor_continues_after_the_last_comment(): void
    {
        $this->assertRecorded('posts/thread-cursor', $this->withoutHotScores());
    }

    public function test_include_last_returns_the_cursor_comment_and_no_more(): void
    {
        $this->assertRecorded('posts/thread-include-last', $this->withoutHotScores());
    }

    public function test_a_post_without_comments_has_an_empty_thread(): void
    {
        $this->vars['ENTITY'] = $this->post2->entity;

        $this->assertRecorded('posts/thread-empty');
    }

    public function test_thread_errors_answer_as_recorded(): void
    {
        $this->assertRecorded('posts/thread-invalid-entity');
        $this->assertRecorded('posts/thread-unknown-entity');
    }

    public function test_replies_carry_the_users_likes(): void
    {
        $this->assertRecorded('posts/replies', $this->withoutHotScores());
        $this->assertRecorded('posts/replies-guest', $this->withoutHotScores());
    }

    public function test_replies_errors_answer_as_recorded(): void
    {
        foreach (['replies-invalid-id', 'replies-unknown-entity', 'replies-unknown-comment'] as $case) {
            $this->assertRecorded('posts/' . $case);
        }
    }

    public function test_nested_returns_the_whole_subtree(): void
    {
        $this->assertRecorded('posts/nested', function (ContractResponse $response): void {
            $this->assertHotScores($response->body->list);
        });
    }

    public function test_nested_errors_keep_the_original_shape_c(): void
    {
        $this->assertRecorded('posts/nested-missing-comment-id');
        $this->assertRecorded('posts/nested-unknown-comment');
    }

    public function test_the_post_level_marks_appear_only_when_true(): void
    {
        $this->like($this->user1['profile'], 'post', $this->post->id);

        $body = $this->send('posts/thread-user')->body;

        $this->assertTrue($body->authorLiked);
        $this->assertObjectNotHasProperty('authorBookmarked', $body);
    }

    public function test_a_trashed_post_shows_no_comments(): void
    {
        // Decision D9: the WordPress post goes to the trash, and so does its Quelora post.
        wp_trash_post((int) $this->post->wpPostId);

        $this->assertSame(404, $this->send('posts/thread-guest')->status);
        $this->assertSame(404, $this->send('posts/replies-guest')->status);
        $nested = $this->send('posts/nested');
        $this->assertSame(500, $nested->status);
        $this->assertSame('Comment not found or not visible', $nested->body->error->message);
    }

    public function test_a_closed_post_still_shows_its_comments(): void
    {
        // Decision D30 closes comment creation (task 2.4); reading is unaffected.
        $this->db()->update(
            $this->table('quelora_posts'),
            ['config' => '{"comment_status":"closed"}'],
            ['_id' => $this->post->id]
        );

        $this->assertSame(200, $this->send('posts/thread-guest')->status);
    }

    public function test_hidden_comments_without_replies_are_never_listed(): void
    {
        $this->db()->update($this->table('quelora_comments'), ['visible' => 0], ['_id' => $this->vars['REPLY_ID']]);

        $nested = $this->send('posts/nested')->body;
        $replies = $this->send('posts/replies')->body;

        $this->assertSame([$this->vars['REPLY_ID_2']], array_column($nested->list, '_id'));
        $this->assertSame([$this->vars['REPLY_ID_2']], array_column($replies->comments->list, '_id'));
    }

    public function test_a_hidden_comment_with_replies_keeps_its_branch_behind_a_placeholder(): void
    {
        // Decision D28: the original cut the branch (NESTED_REPLY_ID became unreachable).
        $this->db()->update($this->table('quelora_comments'), ['visible' => 0], ['_id' => $this->vars['REPLY_ID_2']]);

        $nested = $this->send('posts/nested')->body;

        $this->assertSame([$this->vars['REPLY_ID'], $this->vars['REPLY_ID_2']], array_column($nested->list, '_id'));
        $placeholder = $nested->list[1];
        $this->assertFalse($placeholder->visible);
        $this->assertSame('This comment was removed.', $placeholder->text);
        $this->assertFalse(property_exists($placeholder, 'author'), 'No author.');
        $this->assertSame([$this->vars['NESTED_REPLY_ID']], array_column($placeholder->replies->list, '_id'));
    }

    /**
     * D26 for responses whose order the score does not decide.
     *
     * @return callable(ContractResponse): void
     */
    protected function withoutHotScores(): callable
    {
        return function (ContractResponse $response): void {
            $this->assertHotScores($response->body->comments->list);
        };
    }
}
