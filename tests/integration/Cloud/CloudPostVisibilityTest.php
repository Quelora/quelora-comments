<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud;

use Quelora\Comments\Cloud\Sync\CloudPostStatusJob;
use Quelora\Comments\Cloud\Sync\CloudPostUpsertJob;
use Quelora\Comments\Cloud\Sync\CloudPostVisibility;

/**
 * A post that stops being public in WordPress stops being public in the cloud (stage 5.5, decision D111,
 * specs/cloud-mode.md §6.1): unpublished, made private, scheduled again or given a password, it goes to the cloud's
 * trash, as the local public API stops serving it (D78); public again, it is sent and restored. A public post deleted
 * without going through WordPress's trash goes to the cloud's trash too.
 */
final class CloudPostVisibilityTest extends CloudSyncTestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function hidingChanges(): array
    {
        return [
            'back to draft' => [['post_status' => 'draft']],
            'pending review' => [['post_status' => 'pending']],
            'private' => [['post_status' => 'private']],
            'scheduled again' => [[
                'post_status' => 'future',
                'post_date' => get_date_from_gmt(gmdate('Y-m-d H:i:s', time() + 86400)),
                'post_date_gmt' => gmdate('Y-m-d H:i:s', time() + 86400),
            ]],
            'a password' => [['post_password' => 'synthetic-pass']],
        ];
    }

    /**
     * @dataProvider hidingChanges
     * @param array<string, mixed> $change wp_update_post() arguments.
     */
    public function test_a_post_that_stops_being_public_goes_to_the_cloud_trash_and_comes_back(array $change): void
    {
        $postId = $this->publishedAndSynced();
        $entity = self::entity($postId);

        wp_update_post(['ID' => $postId] + $change);
        self::endRequest();

        $this->assertSame([], self::jobsOf(CloudPostUpsertJob::TYPE), 'Not sent while it is not public.');
        $this->assertSame(
            [CloudPostStatusJob::payload($entity, true)],
            array_column(self::jobsOf(CloudPostStatusJob::TYPE), 'payload')
        );
        self::runQueue();
        $this->assertSame('trash', $this->cloud->nodes[$entity]['status']);
        $this->assertTrue((new CloudPostVisibility())->isHidden($postId));

        // Public again: sent, then restored, in one queue run.
        wp_update_post([
            'ID' => $postId,
            'post_status' => 'publish',
            'post_password' => '',
            'post_date' => current_time('mysql'),
            'post_date_gmt' => current_time('mysql', true),
        ]);
        self::endRequest();
        self::runQueue();

        $this->assertSame('publish', get_post_status($postId));
        $this->assertSame('active', $this->cloud->nodes[$entity]['status']);
        $this->assertSame(
            ['POST /client/' . $this->siteCid . '/v1/nodes/batch-upsert', 'PATCH /client/restore'],
            array_slice($this->cloudCalls(), -2)
        );
        $this->assertFalse((new CloudPostVisibility())->isHidden($postId));
    }

    public function test_publishing_a_new_post_costs_no_restore_call(): void
    {
        $postId = self::factory()->post->create(['post_status' => 'draft']);
        self::endRequest();
        wp_publish_post($postId);
        self::endRequest();
        self::runQueue();

        $this->assertSame(['POST /client/' . $this->siteCid . '/v1/nodes/batch-upsert'], $this->cloudCalls());
        $this->assertSame([], self::jobsOf(CloudPostStatusJob::TYPE));
    }

    public function test_saving_a_draft_that_never_was_public_sends_nothing(): void
    {
        $postId = self::factory()->post->create(['post_status' => 'draft']);
        wp_update_post(['ID' => $postId, 'post_status' => 'pending']);
        wp_trash_post($postId);
        self::endRequest();

        $this->assertSame([], self::jobsOf(CloudPostUpsertJob::TYPE));
        $this->assertSame([], self::jobsOf(CloudPostStatusJob::TYPE), 'Never public: not in the cloud.');
    }

    public function test_a_hidden_post_moved_to_the_trash_is_not_trashed_twice(): void
    {
        $postId = $this->publishedAndSynced();
        wp_update_post(['ID' => $postId, 'post_status' => 'private']);
        self::endRequest();
        self::runQueue();

        wp_trash_post($postId);
        self::endRequest();

        $this->assertSame([], self::jobsOf(CloudPostStatusJob::TYPE));
        $this->assertSame('trash', $this->cloud->nodes[self::entity($postId)]['status']);
    }

    public function test_a_public_post_deleted_at_once_goes_to_the_cloud_trash(): void
    {
        $postId = $this->publishedAndSynced();
        $entity = self::entity($postId);

        wp_delete_post($postId, true);
        self::endRequest();

        $this->assertSame(
            [CloudPostStatusJob::payload($entity, true)],
            array_column(self::jobsOf(CloudPostStatusJob::TYPE), 'payload')
        );
        $this->assertSame([], self::jobsOf(CloudPostUpsertJob::TYPE));
        self::runQueue();
        $this->assertSame('trash', $this->cloud->nodes[$entity]['status']);
    }

    public function test_a_post_deleted_from_the_trash_calls_nothing_more(): void
    {
        $postId = $this->publishedAndSynced();
        wp_trash_post($postId);
        self::endRequest();
        self::runQueue();
        $this->cloud->requests = [];

        wp_delete_post($postId, true);
        self::endRequest();
        self::runQueue();

        $this->assertSame([], $this->cloud->requests);
        $this->assertSame('trash', $this->cloud->nodes[self::entity($postId)]['status']);
    }

    public function test_a_post_published_and_hidden_in_one_request_is_only_trashed(): void
    {
        $postId = self::factory()->post->create(['post_status' => 'publish']);
        wp_update_post(['ID' => $postId, 'post_status' => 'draft']);
        self::endRequest();

        $this->assertSame([], self::jobsOf(CloudPostUpsertJob::TYPE));
        $this->assertCount(1, self::jobsOf(CloudPostStatusJob::TYPE));
    }

    public function test_the_backfill_restores_a_hidden_post_published_while_the_hooks_were_off(): void
    {
        $postId = $this->publishedAndSynced();
        wp_update_post(['ID' => $postId, 'post_status' => 'draft']);
        self::endRequest();
        self::runQueue();
        // Published again without the cloud hooks (a request in local mode, for example).
        $hooks = self::cloudHooks();
        $this->assertNotNull($hooks);
        remove_action('wp_after_insert_post', [$hooks, 'onSaved'], 20);
        wp_publish_post($postId);
        $this->logIn('administrator');

        $this->assertSame(200, $this->call('POST', '/jobs/cloud-backfill/trigger')->get_status());
        self::runQueue();

        $this->assertSame('active', $this->cloud->nodes[self::entity($postId)]['status']);
    }

    /**
     * A published post the cloud received.
     */
    private function publishedAndSynced(): int
    {
        $postId = self::factory()->post->create(['post_status' => 'publish']);
        self::endRequest();
        self::runQueue();
        $this->assertSame('active', $this->cloud->nodes[self::entity($postId)]['status'] ?? null);
        $this->cloud->requests = [];

        return $postId;
    }
}
