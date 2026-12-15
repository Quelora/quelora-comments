<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud;

use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Legal\CloudLegal;
use Quelora\Comments\Cloud\Legal\CloudTermsRequired;
use Quelora\Comments\Cloud\Sync\CloudPostUpsertJob;
use Quelora\Comments\Cloud\Sync\CloudProfileEraseJob;
use Quelora\Comments\Cloud\Sync\CloudProfileUpsertJob;
use Quelora\Comments\Infrastructure\Id\AuthorId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;

/**
 * A site already in cloud mode when a plugin release asks for a newer version of Quelora Cloud's terms (decision
 * D149): the site keeps working, new site data waits in the queue without losing a change or an attempt, the erasure
 * of a deleted account still goes out, the way back to local mode stays open, and an administrator's acceptance lets
 * the waiting jobs run.
 */
final class CloudTermsSyncTest extends CloudSyncTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        $stored = get_option(OptionNames::CLOUD_TERMS);
        update_option(OptionNames::CLOUD_TERMS, ['termsVersion' => '2000-01-01'] + $stored);
    }

    public function test_new_site_data_waits_for_the_new_terms_and_nothing_is_lost(): void
    {
        $postId = self::factory()->post->create(['post_status' => 'publish', 'post_title' => 'Held back']);
        $userId = self::factory()->user->create(['role' => 'subscriber']);
        self::endRequest();

        self::runQueue();

        $this->assertSame([], $this->cloud->requests, 'Nothing is sent.');
        $this->assertSame(0, self::jobsOf(CloudPostUpsertJob::TYPE)[0]['attempts'] ?? null, 'Waiting, not failing.');
        $this->assertSame(0, self::jobsOf(CloudProfileUpsertJob::TYPE)[0]['attempts'] ?? null);
        $this->assertSame(CloudMode::CLOUD, get_option(OptionNames::MODE), 'The site stays in cloud mode.');
        $this->logIn('administrator');
        $status = $this->body($this->call('GET', '/cloud/status'));
        $this->assertFalse($status['terms']['current']);
        $this->assertNull($status['sync']['paused'], 'Not the pause of a refused key.');
        $this->assertGreaterThanOrEqual(2, $status['sync']['pending']);

        $this->assertSame(200, $this->call('POST', '/cloud/terms', [
            'termsVersion' => CloudLegal::TERMS_VERSION,
            'privacyVersion' => CloudLegal::PRIVACY_VERSION,
        ])->get_status());
        self::runQueue();

        $this->assertSame('Held back', $this->cloud->nodes[self::entity($postId)]['title'] ?? null);
        $this->assertArrayHasKey(AuthorId::fromUserId($userId), $this->cloud->profiles);
        $this->assertSame([], self::jobsOf(CloudPostUpsertJob::TYPE));
    }

    public function test_the_erasure_of_a_deleted_account_still_goes_out(): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        $this->cloud->withProfileErase();
        $userId = self::factory()->user->create(['role' => 'subscriber']);
        self::endRequest();
        $author = AuthorId::fromUserId($userId);

        self::deleteAccount($userId);
        self::endRequest();
        self::runQueue();

        $this->assertSame('anonymize', $this->cloud->erased[$author] ?? null);
        $this->assertSame([], self::jobsOf(CloudProfileEraseJob::TYPE));
        $this->assertArrayNotHasKey($author, $this->cloud->profiles, 'The account itself was never sent.');
    }

    public function test_the_way_back_to_local_mode_needs_no_acceptance_but_the_way_in_does(): void
    {
        $this->logIn('administrator');

        $back = $this->call('POST', '/cloud/mode', [
            'mode' => 'local',
            'acknowledge' => ['cloud_data_not_imported'],
        ]);
        $again = $this->call('POST', '/cloud/mode', ['mode' => 'cloud']);

        $this->assertSame(200, $back->get_status(), (string) wp_json_encode($this->body($back)));
        $this->assertSame(CloudMode::LOCAL, get_option(OptionNames::MODE));
        $this->assertSame(409, $again->get_status());
        $this->assertSame(CloudTermsRequired::CODE, $this->body($again)['code']);
        $this->assertSame(CloudMode::LOCAL, get_option(OptionNames::MODE));
        $this->assertSame([], $this->cloud->requests);
    }
}
