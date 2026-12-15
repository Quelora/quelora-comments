<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Posts;

use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Tests\Contract\Harness\ContractAssert;
use Quelora\Comments\Tests\Contract\Harness\Fixture;

/**
 * P4 `PATCH /client/trash` and P5 `PATCH /client/restore` (specs/admin-api.md §3.1) against the golden fixtures, on
 * the recorded post (created by the admin post form, no WordPress post). Differences the spec or a decision gives are
 * applied to the expected body below, each with its reason; everything else must match.
 */
final class PostTrashContractTest extends PostRoutesTestCase
{
    /** The recorded post's entity. */
    private const ENTITY = 'f1f1f1f1f1f1f1f1f1f10004';

    public function test_a_trash_answers_the_post_after_the_change(): void
    {
        $this->storeRecordedPost();
        $fixture = $this->fixture('client/trash');

        $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

        $post = $fixture->responseBody->postObject;
        $post->config = self::expectedConfig();
        // P4: the post after the update (the original answered it as read before). `movedBy` stays null: the
        // WordPress user goes to a local column (specs/data-model.md §3.3).
        $post->deletion = (object) [
            'movedBy' => null,
            'movedToTrashAt' => '<datetime>',
            'scheduledPurgeAt' => '<datetime>',
            'status' => 'trash',
        ];
        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
        $this->assertSame(PostRecord::STATUS_TRASH, $this->posts()->findByEntity(self::ENTITY)?->deletionStatus);
    }

    public function test_a_restore_answers_the_post_after_the_change(): void
    {
        $this->storeRecordedPost();
        $this->dispatcher()->dispatch($this->fixture('client/trash'), ['CID' => self::CID]);
        $fixture = $this->fixture('client/restore');

        $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

        $post = $fixture->responseBody->postObject;
        $post->config = self::expectedConfig();
        // P5: the post after the update (the original answered it as read before, still in the trash). The ids after
        // the recorded `movedBy` are numbered one lower.
        $post->deletion = (object) [
            'movedBy' => null,
            'movedToTrashAt' => null,
            'scheduledPurgeAt' => null,
            'status' => 'active',
        ];
        $post->entity = '<oid:2>';
        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
        $this->assertSame(PostRecord::STATUS_ACTIVE, $this->posts()->findByEntity(self::ENTITY)?->deletionStatus);
    }

    public function test_errors_answer_as_recorded_with_both_keys(): void
    {
        $this->storeRecordedPost();
        $this->dispatcher()->dispatch($this->fixture('client/trash'), ['CID' => self::CID]);

        // In the trash: trashing it again and restoring a missing post are 404s; ids are checked first.
        foreach (
            ['client/trash-already-trashed', 'client/trash-invalid-entity', 'client/restore-invalid-entity'] as $case
        ) {
            $this->assertRecordedWithBothKeys($this->fixture($case));
        }
        $this->dispatcher()->dispatch($this->fixture('client/restore'), ['CID' => self::CID]);
        $this->assertRecordedWithBothKeys($this->fixture('client/restore-not-in-trash'));
    }

    public function test_a_request_without_cid_names_the_site(): void
    {
        $this->storeRecordedPost();
        $fixture = $this->fixture('client/trash-missing-cid');

        $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

        // §0.3: an absent cid names the site, so the post is trashed (the original refused it with 403).
        $this->assertSame(403, $fixture->status, 'The recording refused it.');
        $this->assertSame(200, $response->status);
        $this->assertSame(PostRecord::STATUS_TRASH, $this->posts()->findByEntity(self::ENTITY)?->deletionStatus);
    }

    public function test_another_cid_is_refused(): void
    {
        $this->storeRecordedPost();
        $this->logIn('administrator');

        foreach (['/client/trash', '/client/restore'] as $path) {
            $response = $this->call('PATCH', $path, ['entity' => self::ENTITY, 'cid' => 'QU-ABCDEFGH-IJKLM']);

            $this->assertSame(403, $response->get_status());
            $this->assertSame(
                ['success' => false, 'error' => 'Access denied', 'message' => 'Access denied'],
                $response->get_data()
            );
        }
        $this->assertSame(PostRecord::STATUS_ACTIVE, $this->posts()->findByEntity(self::ENTITY)?->deletionStatus);
    }

    /**
     * Asserts a `{"message"}` error fixture with the `success` and `error` keys the handled-error shape adds (§0.6).
     */
    private function assertRecordedWithBothKeys(Fixture $fixture): void
    {
        $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

        $fixture->responseBody->success = false;
        $fixture->responseBody->error = $fixture->responseBody->message;
        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
    }

    /**
     * The recorded post: created by the admin post form, without a WordPress post.
     */
    private function storeRecordedPost(): void
    {
        $this->posts()->insert(new PostRecord(
            id: self::idAt(1_765_000_300_000),
            entity: self::ENTITY,
            config: [],
            createdAt: SqlDateTime::fromMilliseconds(1_765_000_300_000),
            updatedAt: SqlDateTime::fromMilliseconds(1_765_000_300_000),
            title: 'Contract fixture post four',
            link: 'https://example.test/contract-post-4',
            description: 'Fourth synthetic post, created by the admin post form.'
        ));
    }
}
