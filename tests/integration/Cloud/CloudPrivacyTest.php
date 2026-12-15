<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud;

use Quelora\Comments\Cloud\Connection\CloudDevOverrides;
use Quelora\Comments\Cloud\Legal\CloudLegal;
use Quelora\Comments\Cloud\ModeSwitchFailure;
use Quelora\Comments\Cloud\Privacy\CloudPrivacyTools;
use Quelora\Comments\Cloud\Seo\CloudThreadSnapshots;
use Quelora\Comments\Infrastructure\Cache\WordPressTransients;
use Quelora\Comments\Infrastructure\Id\AuthorId;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Integrations\Privacy\PrivacyTools;
use WP_Error;

/**
 * WordPress's Export and Erase Personal Data tools in cloud mode (stage 5.5, specs/cloud-mode.md §6.1, decisions D98,
 * D112): the member's data in Quelora Cloud comes through the cloud's C6 routes when the cloud reports them; without
 * them the eraser says what it could not erase, and `/cloud/status` says that the switch to cloud mode is blocked.
 */
final class CloudPrivacyTest extends CloudSyncTestCase
{
    private const EMAIL = 'holly-fixture@example.test';

    public function test_the_export_holds_the_clouds_items_next_to_the_local_ones(): void
    {
        $this->cloud->withProfileErase();
        $author = AuthorId::fromUserId($this->member());
        $this->cloud->exports[$author] = [[
            'group_id' => 'quelora-comments-comments',
            'group_label' => 'Quelora Comments comments',
            'item_id' => 'comment-0123456789abcdef01234567',
            'data' => [['name' => 'Text', 'value' => 'A synthetic comment'], ['name' => 'Likes', 'value' => 2]],
        ], ['no' => 'an item WordPress could not show']];

        $exporters = apply_filters('wp_privacy_personal_data_exporters', []);
        $this->assertArrayHasKey(CloudPrivacyTools::KEY, $exporters);
        $this->assertArrayHasKey('quelora-comments-comments', $exporters, 'The local copy is still exported (D96).');

        $page = $exporters[CloudPrivacyTools::KEY]['callback'](self::EMAIL, 1);

        $path = '/client/' . $this->siteCid . '/v1/profiles/' . $author . '/export';
        $this->assertSame(['POST ' . $path], $this->cloudCalls());
        $this->assertSame(['page' => 1], $this->lastBody());
        $this->assertSame([
            'data' => [[
                'group_id' => 'quelora-cloud-quelora-comments-comments',
                'group_label' => 'Quelora Comments comments',
                'item_id' => 'quelora-cloud-comment-0123456789abcdef01234567',
                'data' => [['name' => 'Text', 'value' => 'A synthetic comment'], ['name' => 'Likes', 'value' => '2']],
            ]],
            'done' => true,
        ], $page, 'Prefixed, so WordPress never merges them with the local items of the same comment.');
    }

    public function test_the_erasure_runs_in_the_cloud_and_forgets_the_snapshots(): void
    {
        $this->cloud->withProfileErase();
        $author = AuthorId::fromUserId($this->member());
        $snapshots = new CloudThreadSnapshots(new WordPressTransients(), new WordPressOptionStore());
        $postId = self::factory()->post->create(['post_status' => 'publish']);
        $snapshots->save($postId, $this->siteCid, 1, [['name' => 'Holly', 'text' => 'Hi', 'timestamp' => '']], time());

        $erasers = apply_filters('wp_privacy_personal_data_erasers', []);
        $this->assertArrayHasKey(PrivacyTools::ERASER, $erasers, 'The local copy is still erased.');
        $answer = $erasers[CloudPrivacyTools::KEY]['callback'](self::EMAIL, 1);

        $this->assertSame(
            ['items_removed' => true, 'items_retained' => false, 'messages' => [], 'done' => true],
            $answer
        );
        $this->assertSame(['mode' => 'erase', 'page' => 1], $this->lastBody());
        $this->assertSame('erase', $this->cloud->erased[$author] ?? null, 'D85: texts replaced, profile anonymized.');
        $this->assertNull($snapshots->find($postId, $this->siteCid), 'A snapshot may show the member.');
    }

    public function test_the_clouds_messages_never_reach_the_privacy_screen(): void
    {
        $this->cloud->withProfileErase();
        $this->member();
        $this->cloud->eraseAnswer = [
            'items_retained' => true,
            'messages' => ['<img src=x onerror=alert(1)>', ['not text'], 'Kept for legal reasons'],
        ];

        $answer = apply_filters('wp_privacy_personal_data_erasers', [])[CloudPrivacyTools::KEY]['callback'](
            self::EMAIL,
            1
        );

        $this->assertTrue($answer['items_retained']);
        $this->assertSame(
            ['Quelora Cloud kept some of this personal data, as its privacy policy says: ' . CloudLegal::PRIVACY_URL],
            $answer['messages'],
            'wp-admin inserts the messages as HTML: only the plugin\'s own text (S-22).'
        );

        $this->cloud->eraseAnswer = ['messages' => ['<b>no</b>']];
        $answer = apply_filters('wp_privacy_personal_data_erasers', [])[CloudPrivacyTools::KEY]['callback'](
            self::EMAIL,
            1
        );
        $this->assertSame([], $answer['messages']);
    }

    public function test_a_failed_call_is_an_error_wordpress_shows(): void
    {
        // The cloud reports the routes but does not answer them (404).
        $this->member();

        $export = apply_filters('wp_privacy_personal_data_exporters', [])[CloudPrivacyTools::KEY]['callback'];
        $erase = apply_filters('wp_privacy_personal_data_erasers', [])[CloudPrivacyTools::KEY]['callback'];

        $this->assertInstanceOf(WP_Error::class, $export(self::EMAIL, 1));
        $this->assertInstanceOf(WP_Error::class, $erase(self::EMAIL, 1));
        $this->assertSame('quelora_comments_cloud_erasure_failed', $erase(self::EMAIL, 1)->get_error_code());
    }

    public function test_an_address_without_an_account_calls_nothing(): void
    {
        $this->cloud->withProfileErase();

        $export = apply_filters('wp_privacy_personal_data_exporters', [])[CloudPrivacyTools::KEY]['callback'];
        $erase = apply_filters('wp_privacy_personal_data_erasers', [])[CloudPrivacyTools::KEY]['callback'];

        $this->assertSame(['data' => [], 'done' => true], $export('nobody@example.test', 1));
        $this->assertTrue($erase('nobody@example.test', 1)['done']);
        $this->assertSame([], $this->cloud->requests);
    }

    public function test_the_status_says_the_switch_is_possible_when_the_cloud_offers_the_routes(): void
    {
        $this->logIn('administrator');
        $status = $this->body($this->call('GET', '/cloud/status'));

        $this->assertSame(['available' => true], $status['privacy']);
        // The rest of the migration's checklist (stage 5.7) is MigrationFlowTest's.
        $this->assertNotContains(
            ModeSwitchFailure::PRIVACY_UNAVAILABLE,
            [...$status['switchToCloud']['blockers'], ...$status['switchToCloud']['warnings']]
        );
    }

    public function test_without_the_routes_the_eraser_says_so_and_the_switch_is_blocked_outside_development(): void
    {
        $this->cloud->withoutPrivacy()->withProfileErase();
        $this->logIn('administrator');
        // A connection test records what the cloud reports now.
        $this->assertSame(200, $this->call('POST', '/cloud/test')->get_status());
        $this->cloud->requests = [];
        $this->member();

        $this->assertArrayNotHasKey(
            CloudPrivacyTools::KEY,
            apply_filters('wp_privacy_personal_data_exporters', [])
        );
        $answer = apply_filters('wp_privacy_personal_data_erasers', [])[CloudPrivacyTools::KEY]['callback'](
            self::EMAIL,
            1
        );
        $this->assertSame([], $this->cloud->requests);
        $this->assertFalse($answer['items_removed']);
        $this->assertTrue($answer['items_retained'], 'WordPress reports the data it could not erase.');
        $this->assertStringContainsString('does not offer the erasure', $answer['messages'][0] ?? '');
        $this->assertStringContainsString(CloudLegal::PRIVACY_URL, $answer['messages'][0] ?? '');

        $status = $this->body($this->call('GET', '/cloud/status'));
        $this->assertSame(['available' => false], $status['privacy']);
        $development = (new CloudDevOverrides(
            new WordPressOptionStore(),
            static fn (): string => wp_get_environment_type()
        ))->honoured();
        $switch = $status['switchToCloud'];
        $this->assertSame(
            [!$development, $development],
            [
                in_array(ModeSwitchFailure::PRIVACY_UNAVAILABLE, $switch['blockers'], true),
                in_array(ModeSwitchFailure::PRIVACY_UNAVAILABLE, $switch['warnings'], true),
            ],
            'D98: blocked in production, a warning to acknowledge on a development site.'
        );
    }

    /**
     * The member of the requests: a WordPress account with the request's e-mail address.
     */
    private function member(): int
    {
        $userId = self::factory()->user->create(['role' => 'subscriber', 'user_email' => self::EMAIL]);
        self::endRequest();
        $this->cloud->requests = [];

        return $userId;
    }
}
