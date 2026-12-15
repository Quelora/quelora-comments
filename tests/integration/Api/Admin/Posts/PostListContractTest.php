<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Posts;

use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Tests\Contract\Harness\ContractAssert;
use stdClass;

/**
 * P1 `GET /client/posts` (specs/admin-api.md §3.1) against the golden fixtures, on posts stored like the recorded
 * ones. Differences the spec or a decision gives are applied to the expected body below, each with its reason;
 * everything else must match.
 */
final class PostListContractTest extends PostRoutesTestCase
{
    public function test_the_active_posts_answer_as_recorded_with_the_documented_differences(): void
    {
        $this->storeRecordedPosts();

        foreach (['client/posts', 'client/posts-search', 'client/posts-sort-comments'] as $case) {
            $fixture = $this->fixture($case);

            $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

            foreach ($fixture->responseBody->data->posts as $row) {
                self::withDocumentedRowDifferences($row);
                $row->deleted_at = null;
            }
            ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
        }
    }

    public function test_the_trash_answers_as_recorded_with_the_documented_differences(): void
    {
        $this->storeRecordedPosts();
        $id = self::idAt(1_765_000_300_000);
        $this->posts()->insert(new PostRecord(
            id: $id,
            entity: 'f1f1f1f1f1f1f1f1f1f10004',
            config: [],
            createdAt: SqlDateTime::fromMilliseconds(1_765_000_300_000),
            updatedAt: SqlDateTime::fromMilliseconds(1_765_000_300_000),
            title: 'Contract fixture post four',
            link: 'https://example.test/contract-post-4',
            description: 'Fourth synthetic post, created by the admin post form.'
        ));
        $this->posts()->moveToTrash($id, 1);
        $fixture = $this->fixture('client/posts-trash');

        $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

        $row = $fixture->responseBody->data->posts[0];
        self::withDocumentedRowDifferences($row);
        $row->deleted_at = '<datetime>';
        // specs/data-model.md §3.3 (`moveToTrash`): the cloud's `movedBy` (a dashboard user) stays null; the
        // WordPress user is kept in a local column. The ids after it are numbered one lower.
        $row->deletion->movedBy = null;
        $row->entity = '<oid:2>';
        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
    }

    public function test_an_empty_trash_answers_as_recorded(): void
    {
        $this->storeRecordedPosts();
        $fixture = $this->fixture('client/posts-trash-empty');

        $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
    }

    public function test_a_visitor_is_refused_with_the_wordpress_error(): void
    {
        $fixture = $this->fixture('client/posts-unauthenticated');

        $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

        // §0.2: the dashboard's bearer authentication is not ported; WordPress's refusal of a visitor answers.
        $fixture->responseBody = (object) [
            'code' => 'rest_forbidden',
            'message' => 'Sorry, you are not allowed to do that.',
            'data' => (object) ['status' => 401],
        ];
        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
    }

    /**
     * The two active posts of the recordings, the second one newer.
     */
    private function storeRecordedPosts(): void
    {
        $this->posts()->insert(new PostRecord(
            id: self::idAt(1_765_000_000_000),
            entity: 'f1f1f1f1f1f1f1f1f1f10001',
            config: [],
            createdAt: SqlDateTime::fromMilliseconds(1_765_000_000_000),
            updatedAt: SqlDateTime::fromMilliseconds(1_765_000_000_000),
            reference: 'https://example.test/contract-post',
            title: 'Contract fixture post',
            link: 'https://example.test/contract-post',
            description: 'Synthetic post for contract fixtures.',
            sharesCount: 1,
            likesCount: 1
        ));
        $this->posts()->insert(new PostRecord(
            id: self::idAt(1_765_000_100_000),
            entity: 'f1f1f1f1f1f1f1f1f1f10002',
            config: [],
            createdAt: SqlDateTime::fromMilliseconds(1_765_000_100_000),
            updatedAt: SqlDateTime::fromMilliseconds(1_765_000_100_000),
            reference: 'https://example.test/contract-post-2',
            title: 'Contract fixture post two',
            link: 'https://example.test/contract-post-2',
            description: 'Second synthetic post for contract fixtures.',
            likesCount: 1
        ));
    }

    /**
     * The differences of every row: the complete effective configuration (P1, decision D71; the recorded rows hold
     * the partial trees the reference stack stored) and the comment count the original's projection missed (D2).
     */
    private static function withDocumentedRowDifferences(stdClass $row): void
    {
        $row->config = self::expectedConfig();
        $row->commentsCount = 0;
    }
}
