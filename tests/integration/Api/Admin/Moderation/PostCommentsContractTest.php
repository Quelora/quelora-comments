<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Moderation;

use Quelora\Comments\Tests\Contract\Harness\Fixture;

/**
 * P6 `GET /client/posts/:postId/` (specs/admin-api.md §3.1) against the golden fixtures, on the recorded scenario.
 * Differences the spec or a decision gives are applied to the expected body, each with its reason; everything else
 * must match.
 */
final class PostCommentsContractTest extends ModerationTestCase
{
    public function test_a_page_lists_the_visible_comments_with_their_newest_replies(): void
    {
        $this->assertAdminRecorded('client/post-comments', static fn (Fixture $f) => self::withVisibility($f));
    }

    public function test_the_author_and_search_filters(): void
    {
        $this->assertAdminRecorded('client/post-comments-author', static fn (Fixture $f) => self::withVisibility($f));
        $this->assertAdminRecorded('client/post-comments-search', static fn (Fixture $f) => self::withVisibility($f));
    }

    public function test_the_filters_take_any_text(): void
    {
        // Accents, typographic quotes, punctuation and emoji used to answer 500: wpdb refused them in the query.
        $this->updateComment('COMMENT_ID', ['text' => 'Ñandú de Lucía Fernández: it’s ¿qué? 🙂']);
        $path = '/client/posts/' . $this->post->id;

        foreach (['ñandú', 'Lucía Fernández', 'it’s', '¿qué?', '🙂'] as $query) {
            $found = $this->admin('GET', $path, ['cid' => self::CID, 'search' => $query]);
            $this->assertSame(200, $found->get_status(), $query);
            $this->assertSame([$this->vars['COMMENT_ID']], array_column($found->get_data()['data']['comments'], '_id'));
            // No member's `author` id holds such text.
            $nobody = $this->admin('GET', $path, ['cid' => self::CID, 'author' => $query]);
            $this->assertSame(200, $nobody->get_status(), $query);
            $this->assertSame([], $nobody->get_data()['data']['comments'], $query);
        }
    }

    public function test_errors_answer_as_recorded(): void
    {
        $this->assertAdminRecorded('client/post-comments-invalid-id');
        $this->assertAdminRecorded('client/post-comments-unknown');
    }

    /**
     * `postConfig.visibility`: the recorded post had none stored (the original's creation path never set it), so
     * the original left the key out; the port reads the post's effective configuration (decision D71), which always
     * has one, and P6 lists `visibility` among the fields it answers.
     */
    private static function withVisibility(Fixture $fixture): void
    {
        $fixture->responseBody->data->postConfig->visibility = 'public';
    }
}
