<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Moderation;

/**
 * M3 `PATCH /client/comments/:commentId/hide` and M4 `.../unhide` (specs/admin-api.md §3.2) against the golden
 * fixtures, in the order they were recorded: hide, hide again, unhide, unhide again.
 */
final class CommentVisibilityContractTest extends ModerationTestCase
{
    public function test_hide_and_unhide_answer_as_recorded_and_are_idempotent(): void
    {
        $this->assertAdminRecorded('client/comments-hide');
        $this->assertFalse((bool) (int) $this->rowById($this->vars['REPLY_ID_2'])['visible']);
        $this->assertAdminRecorded('client/comments-hide-again');
        $this->assertSame(1, $this->commentCounter($this->vars['COMMENT_ID'], 'repliesCount'), 'Counted once.');

        $this->assertAdminRecorded('client/comments-unhide');
        $this->assertTrue((bool) (int) $this->rowById($this->vars['REPLY_ID_2'])['visible']);
        $this->assertAdminRecorded('client/comments-unhide-again');
        $this->assertSame(2, $this->commentCounter($this->vars['COMMENT_ID'], 'repliesCount'));
    }

    public function test_errors_answer_as_recorded(): void
    {
        $this->assertAdminRecorded('client/comments-hide-invalid-id');
        $this->assertAdminRecorded('client/comments-hide-unknown');
        // The recording's god user passed the tenant check and then hit the comment's own tenant; the port refuses
        // any other cid with the same answer (§0.3).
        $this->assertAdminRecorded('client/comments-hide-cid-mismatch');
        $this->assertTrue((bool) (int) $this->rowById($this->vars['REPLY_ID_2'])['visible']);
    }

    public function test_a_request_without_cid_names_the_site(): void
    {
        $fixture = $this->adminFixture('client/comments-hide-missing-cid');

        $response = $this->sendAdmin('client/comments-hide-missing-cid');

        // §0.3: an absent cid names the site, so the comment is hidden (the original answered 400 `CID required`).
        $this->assertSame(400, $fixture->status, 'The recording refused it.');
        $this->assertSame(200, $response->status);
        $this->assertFalse((bool) (int) $this->rowById($this->vars['REPLY_ID_2'])['visible']);
    }
}
