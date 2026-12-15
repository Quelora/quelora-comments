<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud;

use Quelora\Comments\Admin\App\AdminBootstrap;
use Quelora\Comments\Admin\Notices\UserNotices;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\ModeSwitchFailure;
use Quelora\Comments\Cloud\Privacy\CloudPrivacyTools;
use Quelora\Comments\Cloud\Seo\CloudSeoRefreshJob;
use Quelora\Comments\Cloud\Seo\CloudThreadSnapshots;
use Quelora\Comments\Cloud\Sync\CloudPostUpsertJob;
use Quelora\Comments\Cloud\Sync\CloudProfileUpsertJob;
use Quelora\Comments\Cloud\Sync\CloudSyncPause;
use Quelora\Comments\Infrastructure\Cache\WordPressTransients;
use Quelora\Comments\Infrastructure\Id\AuthorId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\SetupState;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_Error;

/**
 * A site in cloud mode whose Quelora Cloud tenant is suspended (bridge contract v1 §4, decision D150): the cloud
 * refuses the sync and admin routes and the public API with `403 tenant_suspended`, and keeps whoami, the integration
 * config and the exports open. The site learns the status from whoami and from the refusals, holds the jobs that send
 * site data without spending their attempts, says so on its own screens, keeps the way out (the personal data export,
 * the way back to local mode and the export that follows it), and resumes when the tenant is active again.
 */
final class CloudTenantSuspendedTest extends CloudSyncTestCase
{
    private const EMAIL = 'juniper-fixture@example.test';

    public function test_a_connection_test_learns_the_suspension_and_the_sending_jobs_wait_losing_nothing(): void
    {
        $this->cloud->suspended = true;
        $this->logIn('administrator');

        $test = $this->body($this->call('POST', '/cloud/test'));

        $this->assertTrue($test['success'], 'The key is fine: whoami stays open (contract v1 §7 item 7).');
        $status = $this->body($this->call('GET', '/cloud/status'));
        $this->assertSame('suspended', $status['status']['tenant']['status']);
        $this->assertNull($status['sync']['paused'], 'Not the pause of a refused key.');

        $postId = self::factory()->post->create(['post_status' => 'publish', 'post_title' => 'Waiting post']);
        $userId = self::factory()->user->create(['role' => 'subscriber']);
        self::endRequest();
        $this->cloud->requests = [];
        self::runQueue();

        $this->assertSame([], $this->cloud->requests, 'Nothing is sent while the tenant is suspended.');
        $this->assertSame(0, self::jobsOf(CloudPostUpsertJob::TYPE)[0]['attempts'] ?? null, 'Held, not failing.');
        $this->assertSame(0, self::jobsOf(CloudProfileUpsertJob::TYPE)[0]['attempts'] ?? null);

        // The account is paid: the next screen that reads the cloud learns it, and the held jobs run.
        $this->cloud->suspended = false;
        $this->assertSame(200, $this->call('GET', '/stats/get', null, ['cid' => 'local'])->get_status());
        $this->assertFalse(self::status()->tenantSuspended());
        self::runQueue();

        $this->assertSame('Waiting post', $this->cloud->nodes[self::entity($postId)]['title'] ?? null);
        $this->assertArrayHasKey(AuthorId::fromUserId($userId), $this->cloud->profiles);
        $this->assertSame([], self::jobsOf(CloudPostUpsertJob::TYPE));
    }

    public function test_a_refused_screen_says_why_and_the_job_that_met_the_refusal_waits_an_hour(): void
    {
        $this->cloud->suspended = true;
        $this->logIn('administrator');

        $screen = $this->call('GET', '/stats/get', null, ['cid' => 'local']);

        $this->assertSame(403, $screen->get_status());
        $this->assertSame(CloudFailure::SUSPENDED, $this->body($screen)['code']);
        $this->assertStringContainsString('export your data and return to local mode', $this->body($screen)['message']);
        $this->assertTrue(self::status()->tenantSuspended());
        $this->assertNull($this->body($this->call('GET', '/cloud/status'))['sync']['paused']);
        $this->assertSame(
            [ModeSwitchFailure::TENANT_SUSPENDED],
            array_values(array_intersect(
                [ModeSwitchFailure::TENANT_SUSPENDED],
                array_column($this->body($this->call('GET', '/cloud/migration'))['checks'] ?? [], 'code')
            )),
            'The connection check of the move says it too.'
        );
    }

    public function test_the_first_job_to_meet_the_suspension_waits_and_records_it(): void
    {
        $this->cloud->suspended = true;
        self::factory()->post->create(['post_status' => 'publish']);
        self::endRequest();

        self::runQueue();
        self::runQueue();

        $this->assertTrue(self::status()->tenantSuspended());
        $jobs = self::jobsOf(CloudPostUpsertJob::TYPE);
        $this->assertCount(1, $jobs, 'Kept.');
        $this->assertSame(1, $jobs[0]['attempts'], 'One attempt met the refusal; the runner holds the job since.');
        $this->assertGreaterThan(gmdate('Y-m-d H:i:s', time() + 3000), $jobs[0]['run_after'], 'An hour later.');
    }

    public function test_the_way_out_stays_open_the_personal_data_export_the_way_back_and_the_export(): void
    {
        $this->cloud->withProfileErase();
        $this->cloud->suspended = true;
        $author = AuthorId::fromUserId(self::factory()->user->create(['user_email' => self::EMAIL]));
        $this->cloud->exports[$author] = [[
            'group_id' => 'quelora-comments-comments',
            'group_label' => 'Quelora Comments comments',
            'item_id' => 'comment-0123456789abcdef01234567',
            'data' => [['name' => 'Text', 'value' => 'A synthetic comment']],
        ]];

        $page = apply_filters('wp_privacy_personal_data_exporters', [])[CloudPrivacyTools::KEY]['callback'](
            self::EMAIL,
            1
        );

        $this->assertCount(1, $page['data'], 'The cloud lets a suspended site take its data out (contract v1 §4).');

        $this->logIn('administrator');
        $back = $this->call('POST', '/cloud/mode', [
            'mode' => 'local',
            'acknowledge' => ['cloud_data_not_imported'],
        ]);
        $this->assertSame(200, $back->get_status(), (string) wp_json_encode($this->body($back)));
        $this->assertSame(CloudMode::LOCAL, get_option(OptionNames::MODE));

        $export = $this->call('POST', '/cloud/export');
        $this->assertSame(202, $export->get_status(), (string) wp_json_encode($this->body($export)));
    }

    public function test_an_erasure_the_cloud_refuses_says_so_and_forgets_the_snapshots(): void
    {
        $this->cloud->withProfileErase();
        $this->cloud->suspended = true;
        self::factory()->user->create(['user_email' => self::EMAIL]);
        $postId = self::factory()->post->create(['post_status' => 'publish']);
        $snapshots = new CloudThreadSnapshots(new WordPressTransients(), new WordPressOptionStore());
        $comment = ['name' => 'Juniper', 'text' => 'Hi', 'timestamp' => ''];
        $snapshots->save($postId, $this->siteCid, 1, [$comment], time());

        $answer = apply_filters('wp_privacy_personal_data_erasers', [])[CloudPrivacyTools::KEY]['callback'](
            self::EMAIL,
            1
        );

        $this->assertInstanceOf(WP_Error::class, $answer);
        $this->assertSame(CloudFailure::SUSPENDED, $answer->get_error_code());
        $this->assertNull($snapshots->find($postId, $this->siteCid), 'The site no longer shows the member.');
    }

    public function test_readers_keep_the_last_snapshot_and_its_refresh_ends_quietly(): void
    {
        $postId = self::factory()->post->create(['post_status' => 'publish', 'comment_status' => 'open']);
        self::endRequest();
        self::runQueue();
        $snapshots = new CloudThreadSnapshots(new WordPressTransients(), new WordPressOptionStore());
        $comments = [['name' => 'Rowan', 'text' => 'Kept for readers', 'timestamp' => '2026-12-05T00:00:00.000Z']];
        $snapshots->save($postId, $this->siteCid, 1, $comments, time() - CloudThreadSnapshots::MAX_AGE - 5);
        $this->assertStringNotContainsString('Kept for readers', $this->view($postId), 'Older than a day: nothing.');

        $this->cloud->suspended = true;
        self::runQueue();

        $this->assertTrue(self::status()->tenantSuspended(), 'The refresh learned it from the public API.');
        $this->assertSame([], self::jobsOf(CloudSeoRefreshJob::TYPE), 'Done, not failing.');
        $this->assertSame([], self::jobsOf(CloudSeoRefreshJob::TYPE, 'failed'));
        $this->assertStringContainsString('Kept for readers', $this->view($postId), 'The thread as it stands.');

        // A later page view queues the refresh again, which learns that the tenant is active again.
        $this->cloud->suspended = false;
        $snapshots->save($postId, $this->siteCid, 1, $comments, time() - CloudThreadSnapshots::MAX_AGE - 5);
        $this->view($postId);
        self::runQueue();
        $this->assertFalse(self::status()->tenantSuspended());
    }

    public function test_the_admin_app_says_it_on_the_plugins_own_screens_in_cloud_mode_only(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $options = new WordPressOptionStore();
        $bootstrap = new AdminBootstrap(
            '1.2.3',
            new SetupState($options),
            null,
            null,
            new CloudMode($options),
            new CloudStatus($options),
            new CloudSyncPause($options, static fn (): int => 1800000000),
            new UserNotices('1.2.3')
        );
        $this->assertFalse($bootstrap->data()['cloudSuspended']);

        self::status()->recordTenant(CloudStatus::TENANT_SUSPENDED, time());

        $this->assertTrue($bootstrap->data()['cloudSuspended']);
        update_option(OptionNames::MODE, CloudMode::LOCAL);
        $this->assertFalse($bootstrap->data()['cloudSuspended'], 'A site back in local mode is not nagged.');
    }

    private static function status(): CloudStatus
    {
        return new CloudStatus(new WordPressOptionStore());
    }

    /**
     * A visitor's view of the post's content.
     */
    private function view(int $postId): string
    {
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
}
