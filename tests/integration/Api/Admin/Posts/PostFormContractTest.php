<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Posts;

use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Tests\Contract\Harness\ContractAssert;

/**
 * P2 `GET /client/post/:cid/:entity/` and P3 `PUT /client/upsert-post` (specs/admin-api.md §3.1) against the golden
 * fixtures.
 *
 * The recordings are the cloud's answers for posts the dashboard created by entity, which the plugin still accepts
 * for an entity without a WordPress post. Differences the spec or a decision gives are applied to the expected body
 * below, each with its reason; everything else must match.
 */
final class PostFormContractTest extends PostRoutesTestCase
{
    /** The recorded post of `client/post`. */
    private const RECORDED = [
        'title' => 'Contract fixture post',
        'description' => 'Synthetic post for contract fixtures.',
        'link' => 'https://example.test/contract-post',
    ];

    public function test_a_stored_post_answers_as_recorded_with_the_documented_differences(): void
    {
        $entity = 'f1f1f1f1f1f1f1f1f1f10001';
        $this->posts()->insert(new PostRecord(
            id: ObjectIdGenerator::fromSystem()->generate(),
            entity: $entity,
            config: [],
            createdAt: SqlDateTime::fromMilliseconds(1_765_000_000_000),
            updatedAt: SqlDateTime::fromMilliseconds(1_765_000_000_000),
            reference: self::RECORDED['link'],
            title: self::RECORDED['title'],
            link: self::RECORDED['link'],
            description: self::RECORDED['description'],
            sharesCount: 1,
            likesCount: 1
        ));
        $fixture = $this->fixture('client/post');

        $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID, 'ENTITY' => $entity]);

        $data = $fixture->responseBody->data;
        // P2, Defect D5 and decision D71: the complete effective configuration, not the original's partial copy.
        $data->config = self::expectedConfig([]);
        // P2, Defect D2: the comment count the original's projection missed.
        $data->commentsCount = 0;
        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
    }

    public function test_an_entity_without_a_post_is_created_from_the_query_with_the_documented_differences(): void
    {
        $fixture = $this->fixture('client/post-create');

        $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

        $data = $fixture->responseBody->data;
        // D71: the effective configuration; the query's category and tags are the post's overrides, its language
        // (`en-US` → `en`) is the site's.
        $data->config = self::expectedConfig(['category' => 'Fixtures', 'tags' => ['fixture', 'contract']]);
        $data->commentsCount = 0;
        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
        $stored = $this->posts()->findByEntity('f1f1f1f1f1f1f1f1f1f10003');
        $this->assertNotNull($stored);
        $this->assertSame(['tags' => ['fixture', 'contract'], 'category' => 'Fixtures'], $stored->config);
    }

    public function test_load_errors_answer_as_recorded(): void
    {
        foreach (['client/post-invalid-entity', 'client/post-not-found'] as $case) {
            $fixture = $this->fixture($case);

            $response = $this->dispatcher()->dispatch($fixture, [
                'CID' => self::CID,
                'UNKNOWN_ID' => 'f1f1f1f1f1f1f1f1f1f1ffff',
            ]);

            ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
        }
    }

    public function test_an_update_answers_as_recorded_with_the_documented_differences(): void
    {
        $this->dispatcher()->dispatch($this->fixture('client/post-create'), ['CID' => self::CID]);
        $fixture = $this->fixture('client/upsert-post');

        $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

        // D71: the post's overrides over the site's defaults, not the request over the Post.config defaults
        // (moderation.enable_content_moderation follows the site: false).
        $fixture->responseBody->post->config = self::expectedConfig([
            'interaction' => ['allow_shares' => false],
            'category' => 'Fixtures',
            'tags' => ['fixture', 'contract'],
        ]);
        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
        $stored = $this->posts()->findByEntity('f1f1f1f1f1f1f1f1f1f10003');
        $this->assertNotNull($stored);
        $this->assertSame(
            ['interaction' => ['allow_shares' => false], 'tags' => ['fixture', 'contract'], 'category' => 'Fixtures'],
            $stored->config,
            'Only what differs from the site is stored.'
        );
    }

    public function test_a_new_entity_is_created_with_the_documented_differences(): void
    {
        $fixture = $this->fixture('client/upsert-post-create');

        $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

        // Defect D16: an insert answers "created"; the original never did.
        $fixture->responseBody->message = 'Post successfully created.';
        // D71 and D16: the site's defaults (tags `[]` instead of the demo tags, content moderation off).
        $fixture->responseBody->post->config = self::expectedConfig([]);
        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
        $stored = $this->posts()->findByEntity('f1f1f1f1f1f1f1f1f1f10004');
        $this->assertNotNull($stored);
        $this->assertSame([], $stored->config);
    }

    public function test_save_errors_answer_as_recorded_with_both_keys(): void
    {
        foreach (['client/upsert-post-invalid-entity', 'client/upsert-post-missing-cid'] as $case) {
            $fixture = $this->fixture($case);

            $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

            // §0.6: the posts write routes answered `{"message"}`; the handled-error shape adds `success` and `error`.
            $fixture->responseBody->success = false;
            $fixture->responseBody->error = $fixture->responseBody->message;
            ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
        }
    }
}
