<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud;

use Quelora\Comments\Cloud\Seo\CloudSeoRefreshJob;
use Quelora\Comments\Cloud\Seo\CloudThreadSnapshots;
use Quelora\Comments\Infrastructure\Cache\WordPressTransients;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;

/**
 * The no-JavaScript list of a post's latest comments in cloud mode (stage 5.5, specs/cloud-mode.md §6.2, decisions
 * D105, D110): the page shows a snapshot of the cloud's public thread and never calls the cloud; a missing or old
 * snapshot queues `cloud-seo-refresh`, whose call has a budget of 1.5 s.
 */
final class CloudSeoTest extends CloudSyncTestCase
{
    private const LIST = 'class="quelora-recent-comments"';

    public function test_a_page_view_never_calls_the_cloud_and_shows_the_snapshot_the_queue_takes(): void
    {
        [$postId, $entity] = $this->syncedPost();
        $this->cloud->threads[$entity] = self::thread($entity, 3, [
            self::comment('Ash', 'The <b>newest</b> one', true),
            self::comment('Hidden', 'Not visible', false),
            self::comment('Birch', 'An older one', true),
        ]);

        $first = $this->view($postId);
        $second = $this->view($postId);

        $this->assertSame([], $this->cloud->requests, 'No cloud call during a page view.');
        $this->assertStringNotContainsString(self::LIST, $first . $second, 'Nothing to show yet.');
        $this->assertSame(
            [CloudSeoRefreshJob::payload($postId)],
            array_column(self::jobsOf(CloudSeoRefreshJob::TYPE), 'payload'),
            'One refresh for both views.'
        );

        self::runQueue();

        $this->assertSame(['GET /posts/' . $entity . '/thread'], $this->cloudCalls());
        $request = $this->cloud->requests[0];
        $headers = array_change_key_case($request['headers']);
        $this->assertSame(['sort' => 'newest'], $this->lastQuery());
        $this->assertSame(1.5, $request['timeout'], 'The budget of D105.');
        $this->assertSame($this->siteCid, $headers['x-client-id'] ?? null);
        $this->assertArrayNotHasKey('authorization', $headers, 'The public, anonymous route.');
        $this->cloud->requests = [];

        $html = $this->view($postId);

        $this->assertSame([], $this->cloud->requests);
        $this->assertStringContainsString(self::LIST, $html);
        $this->assertStringContainsString('3 comments', $html, 'The cloud\'s total.');
        $this->assertStringContainsString('Ash', $html);
        $this->assertStringContainsString('The &lt;b&gt;newest&lt;/b&gt; one', $html, 'Text, not markup.');
        $this->assertStringContainsString('Birch', $html);
        $this->assertStringNotContainsString('Not visible', $html, 'Only visible comments.');
        $this->assertLessThan(strpos($html, 'Birch'), strpos($html, 'Ash'), 'Newest first.');
        $this->assertSame([], self::jobsOf(CloudSeoRefreshJob::TYPE), 'A fresh snapshot queues nothing.');
    }

    public function test_an_old_snapshot_is_shown_while_it_is_refreshed_and_a_too_old_one_is_not(): void
    {
        [$postId] = $this->syncedPost();
        $snapshots = self::snapshots();
        $comments = [['name' => 'Cedar', 'text' => 'From an hour ago', 'timestamp' => '2026-12-05T00:00:00.000Z']];
        $snapshots->save($postId, $this->siteCid, 1, $comments, time() - CloudThreadSnapshots::FRESH - 5);

        $this->assertStringContainsString('From an hour ago', $this->view($postId));
        $this->assertCount(1, self::jobsOf(CloudSeoRefreshJob::TYPE), 'Refreshed in the background.');
        $this->assertSame([], $this->cloud->requests);

        $snapshots->save($postId, $this->siteCid, 1, $comments, time() - CloudThreadSnapshots::MAX_AGE - 5);
        $this->assertStringNotContainsString(self::LIST, $this->view($postId), 'Older than a day: nothing.');
    }

    public function test_a_post_the_cloud_does_not_serve_gets_an_empty_snapshot(): void
    {
        [$postId, $entity] = $this->syncedPost();
        $this->cloud->threads[$entity] = self::thread($entity, 1, [self::comment('Dell', 'Gone soon', true)]);
        unset($this->cloud->nodes[$entity]);

        $this->view($postId);
        self::runQueue();

        $this->assertSame(['GET /posts/' . $entity . '/thread'], $this->cloudCalls(), 'A 404.');
        $snapshot = self::snapshots()->find($postId, $this->siteCid);
        $this->assertSame([0, []], [$snapshot['total'] ?? null, $snapshot['comments'] ?? null]);
        $this->assertStringNotContainsString(self::LIST, $this->view($postId));
        $this->assertSame([], self::jobsOf(CloudSeoRefreshJob::TYPE), 'Empty, but fresh.');
    }

    public function test_a_post_that_is_not_public_any_more_is_not_asked_for(): void
    {
        [$postId] = $this->syncedPost();
        $this->view($postId);
        wp_update_post(['ID' => $postId, 'post_password' => 'synthetic-pass']);
        self::endRequest();
        $this->cloud->requests = [];

        self::runQueue();

        $this->assertNotContains('GET /posts/' . self::entity($postId) . '/thread', $this->cloudCalls());
        $this->assertSame(0, self::snapshots()->find($postId, $this->siteCid)['total'] ?? null);
    }

    public function test_an_outage_keeps_the_older_snapshot_and_the_job_retries(): void
    {
        [$postId, $entity] = $this->syncedPost();
        $comments = [['name' => 'Elm', 'text' => 'Still here', 'timestamp' => '2026-12-05T00:00:00.000Z']];
        self::snapshots()->save($postId, $this->siteCid, 1, $comments, time() - CloudThreadSnapshots::FRESH - 5);
        $this->cloud->publicOutage['/posts/' . $entity . '/thread'] = '503 {"message":"Unavailable"}';

        $this->view($postId);
        self::runQueue();

        $this->assertStringContainsString('Still here', $this->view($postId));
        $jobs = self::jobsOf(CloudSeoRefreshJob::TYPE);
        $this->assertCount(1, $jobs, 'Retried later.');
        $this->assertSame(1, $jobs[0]['attempts']);
    }

    public function test_an_erasure_in_the_cloud_forgets_every_snapshot(): void
    {
        [$postId] = $this->syncedPost();
        $comments = [['name' => 'Fir', 'text' => 'To forget', 'timestamp' => '2026-12-05T00:00:00.000Z']];
        self::snapshots()->save($postId, $this->siteCid, 1, $comments, time());
        $this->assertStringContainsString('To forget', $this->view($postId));

        $this->cloud->withProfileErase();
        $userId = self::factory()->user->create(['role' => 'subscriber']);
        require_once ABSPATH . 'wp-admin/includes/user.php';
        self::deleteAccount($userId);
        self::endRequest();
        self::runQueue();

        $this->assertNull(self::snapshots()->find($postId, $this->siteCid));
        $this->assertStringNotContainsString('To forget', $this->view($postId));
    }

    /**
     * A published post the cloud received, and its entity.
     *
     * @return array{0: int, 1: string}
     */
    private function syncedPost(): array
    {
        $postId = self::factory()->post->create(['post_status' => 'publish', 'comment_status' => 'open']);
        self::endRequest();
        self::runQueue();
        $entity = self::entity($postId);
        $this->assertSame('active', $this->cloud->nodes[$entity]['status'] ?? null);
        $this->cloud->requests = [];

        return [$postId, $entity];
    }

    /**
     * A visitor's view of the post's content, where the anchor holds the list.
     */
    private function view(int $postId): string
    {
        // A new request: the plugin prints each anchor once per page.
        self::loadPlugin();
        $this->go_to((string) get_permalink($postId));
        ob_start();
        while (have_posts()) {
            the_post();
            the_content();
        }
        wp_reset_postdata();

        return (string) ob_get_clean();
    }

    private static function snapshots(): CloudThreadSnapshots
    {
        return new CloudThreadSnapshots(new WordPressTransients(), new WordPressOptionStore());
    }

    /**
     * A body of the cloud's public thread route.
     *
     * @param list<array<string, mixed>> $list
     * @return array<string, mixed>
     */
    private static function thread(string $entity, int $total, array $list): array
    {
        return [
            'entity' => $entity,
            'likes' => 0,
            'shares' => 0,
            'comments' => ['total' => $total, 'hasMore' => false, 'list' => $list, 'lastCommentId' => null],
        ];
    }

    /**
     * A comment of the cloud's thread, with the fields the snapshot reads and some it leaves.
     *
     * @return array<string, mixed>
     */
    private static function comment(string $name, string $text, bool $visible): array
    {
        return [
            '_id' => substr(hash('sha256', $name), 0, 24),
            'profile' => ['name' => $name, 'author' => substr(hash('sha256', 'author-' . $name), 0, 24)],
            'text' => $text,
            'timestamp' => '2026-12-05T00:00:00.000Z',
            'visible' => $visible,
            'likesCount' => 0,
        ];
    }
}
