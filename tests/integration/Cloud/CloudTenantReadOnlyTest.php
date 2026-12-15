<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud;

use Quelora\Comments\Admin\App\AdminBootstrap;
use Quelora\Comments\Admin\Notices\UserNotices;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Sync\CloudPostUpsertJob;
use Quelora\Comments\Cloud\Sync\CloudProfileUpsertJob;
use Quelora\Comments\Cloud\Sync\CloudSyncPause;
use Quelora\Comments\Infrastructure\Id\AuthorId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\SetupState;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;

/**
 * A site in cloud mode whose Quelora Cloud tenant is read-only (bridge contract v1 §7 item 18, decision D154): the
 * account's plan ended, so the cloud keeps serving everything (sync, admin, moderation, exports) and refuses only new
 * comments and replies. The site learns the status from whoami, holds no job, keeps every screen, says it on its own
 * screens, and keeps the status until whoami reports the plan back: an answer of a route that stays open to a
 * read-only tenant does not clear it.
 */
final class CloudTenantReadOnlyTest extends CloudSyncTestCase
{
    public function test_a_connection_test_learns_it_and_nothing_is_held(): void
    {
        $this->cloud->readOnly = true;
        $this->logIn('administrator');

        $test = $this->body($this->call('POST', '/cloud/test'));

        $this->assertTrue($test['success'], 'Whoami and every route the test calls stay open.');
        $status = $this->body($this->call('GET', '/cloud/status'));
        $this->assertSame('read_only', $status['status']['tenant']['status']);
        $this->assertNull($status['sync']['paused']);

        $postId = self::factory()->post->create(['post_status' => 'publish', 'post_title' => 'Sent anyway']);
        $userId = self::factory()->user->create(['role' => 'subscriber']);
        self::endRequest();
        self::runQueue();

        $this->assertSame('Sent anyway', $this->cloud->nodes[self::entity($postId)]['title'] ?? null, 'Not held.');
        $this->assertArrayHasKey(AuthorId::fromUserId($userId), $this->cloud->profiles);
        $this->assertSame([], self::jobsOf(CloudPostUpsertJob::TYPE));
        $this->assertSame([], self::jobsOf(CloudProfileUpsertJob::TYPE));
        $this->assertTrue(self::status()->tenantReadOnly(), 'The sync answers did not clear it.');
    }

    public function test_screens_keep_working_and_their_answers_do_not_clear_it(): void
    {
        $this->cloud->readOnly = true;
        self::status()->recordTenant(CloudStatus::TENANT_READ_ONLY, time() - 60);
        $this->logIn('administrator');

        $screen = $this->call('GET', '/stats/get', null, ['cid' => 'local']);

        $this->assertSame(200, $screen->get_status(), 'The admin and moderation routes stay open.');
        $this->assertTrue(self::status()->tenantReadOnly());
        $this->assertNotContains(
            'quelora_cloud_read_only',
            array_column($this->body($this->call('GET', '/cloud/migration'))['checks'] ?? [], 'code'),
            'No blocked screen: the way back and the export stay as they are.'
        );
    }

    public function test_whoami_clears_it_once_the_plan_is_back(): void
    {
        $this->cloud->readOnly = true;
        $this->logIn('administrator');
        $this->call('POST', '/cloud/test');
        $this->assertTrue(self::status()->tenantReadOnly());

        $this->cloud->readOnly = false;
        $this->call('GET', '/stats/get', null, ['cid' => 'local']);
        $this->assertTrue(self::status()->tenantReadOnly(), 'A screen proves nothing about the plan.');

        $this->call('POST', '/cloud/test');

        $this->assertSame('active', self::status()->tenant()['status'] ?? null);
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
        $this->assertFalse($bootstrap->data()['cloudReadOnly']);

        self::status()->recordTenant(CloudStatus::TENANT_READ_ONLY, time());

        $this->assertTrue($bootstrap->data()['cloudReadOnly']);
        $this->assertFalse($bootstrap->data()['cloudSuspended'], 'Read-only is not a suspension.');
        update_option(OptionNames::MODE, CloudMode::LOCAL);
        $this->assertFalse($bootstrap->data()['cloudReadOnly'], 'A site back in local mode is not nagged.');
    }

    private static function status(): CloudStatus
    {
        return new CloudStatus(new WordPressOptionStore());
    }
}
