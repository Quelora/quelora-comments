<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Profiles;

use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Tests\Contract\Harness\ContractAssert;

/**
 * Bookmarks, blocks, member reports, settings and field edits (specs/public-api.md §6) against the golden fixtures.
 * ProfileWritesContractPersistentCacheTest runs the same cases on a persistent object cache.
 */
class ProfileWritesContractTest extends ProfilesTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        $this->vars['RUN'] = '1';
    }

    public function test_bookmarks_answer_as_recorded(): void
    {
        // The bookmark cases were recorded before user 1 bookmarked the post.
        $this->db()->delete(
            $this->table(TableRegistry::PROFILE_BOOKMARKS),
            ['profile_id' => $this->user1['profile']->id]
        );
        $this->addToProfile($this->user1['profile']->id, 'bookmarksCount', -1);

        $this->assertRecorded('profile/bookmark');
        $this->assertRecorded('profile/bookmark-removed');
        $this->assertRecorded('profile/bookmark-again');
        $this->assertRecorded('profile/bookmark-invalid-entity');
        $this->assertRecorded('profile/bookmark-unknown-entity');

        $this->assertSame(1, $this->profileCounter($this->user1['profile']->id, 'bookmarksCount'));
    }

    public function test_bookmarks_follow_the_posts_switch(): void
    {
        // Decision D132: off, a new bookmark is refused as likes and shares are; an existing one can be removed.
        $this->db()->delete(
            $this->table(TableRegistry::PROFILE_BOOKMARKS),
            ['profile_id' => $this->user1['profile']->id]
        );
        $path = '/profile/' . $this->post->entity . '/bookmark';
        $this->bookmarksAllowed(false);

        $refused = $this->call('POST', $path);
        $this->bookmarksAllowed(true);
        $added = $this->call('POST', $path);
        $this->bookmarksAllowed(false);
        $removed = $this->call('POST', $path);

        $this->assertSame(['status' => 403, 'body' => ['message' => 'Bookmarks are not allowed.']], $refused);
        $this->assertSame(['status' => 200, 'body' => ['status' => 'ok', 'attach' => true]], $added);
        $this->assertSame(['status' => 200, 'body' => ['status' => 'ok', 'attach' => false]], $removed);
    }

    public function test_blocks_answer_as_recorded(): void
    {
        $this->assertRecorded('profile/block');
        $this->assertRecorded('profile/block-already');
        $this->assertRecorded('profile/unblock');
        $this->assertRecorded('profile/unblock-not-blocked');
        $this->assertRecorded('profile/block-unknown');
        $this->assertRecorded('profile/unblock-unknown');
    }

    public function test_blocking_oneself_is_refused(): void
    {
        // Decision D31: the original created the block.
        $response = $this->call('POST', '/profile/' . $this->vars['AUTHOR'] . '/block');

        $this->assertSame(
            ['status' => 400, 'body' => ['success' => false, 'message' => 'Cannot block yourself.']],
            $response
        );
        $this->assertSame(0, $this->profileCounter($this->user1['profile']->id, 'blockedCount'));
    }

    public function test_member_reports_answer_as_recorded(): void
    {
        $this->assertRecorded('profile/report-invalid-reason');
        $this->assertRecorded('profile/report');
        $this->assertRecorded('profile/report-repeat');
        $this->assertRecorded('profile/report-self');
        $this->assertRecorded('profile/report-with-block');
        $this->assertRecorded('profile/unblock-after-report');

        $this->assertSame(['spam'], $this->entryTypes($this->user2['profile']->id));
        $this->assertSame(['offensive'], $this->entryTypes($this->user1['profile']->id));
    }

    public function test_reporting_an_unknown_member_is_not_found(): void
    {
        // Decision D31: 404 instead of the original's 500.
        $response = $this->send('profile/report-unknown');

        $this->assertSame(500, $this->fixture('profile/report-unknown')->status);
        $this->assertSame(404, $response->status);
        $this->assertEquals((object) ['message' => 'Profile not found.'], $response->body);
    }

    public function test_settings_answer_as_recorded(): void
    {
        $this->assertRecorded('profile/settings', [self::class, 'withSettingsIds']);
        $this->assertRecorded('profile/settings-alias', [self::class, 'withSettingsIds']);
        foreach (['invalid-key', 'invalid-visibility', 'missing-value'] as $case) {
            $this->assertRecorded('profile/settings-' . $case);
        }
    }

    public function test_the_language_setting_is_also_the_locale(): void
    {
        $response = $this->call('PATCH', '/profile/settings', [
            'key' => 'settings.interface.defaultLanguage',
            'value' => 'auto',
        ]);

        $this->assertSame('auto', $response['body']['profile']['settings']['interface']['defaultLanguage']);
        $this->assertSame('auto', $response['body']['profile']['locale']);
    }

    public function test_field_edits_answer_as_recorded(): void
    {
        $this->assertRecorded('profile/update-fields-nochanges');
        foreach (
            [
                'invalid-name',
                'name-taken',
                'password-without-original',
                'weak-password',
                'wrong-password',
                'invalid-vault-pepper',
            ] as $case
        ) {
            $this->assertRecorded('profile/update-fields-' . $case);
        }
        // Recorded after the e-mail notifications were turned off.
        $this->send('profile/settings');
        $this->assertRecorded('profile/update-fields-names', [self::class, 'withSettingsIds']);

        $this->assertSame('Renamed', get_user_meta($this->user1['userId'], 'last_name', true));
    }

    public function test_a_new_handle_answers_as_recorded(): void
    {
        // Recorded on a member without content whose handle became "fixtureone".
        $this->db()->update(
            $this->table(TableRegistry::PROFILES),
            ['name' => 'scenarioone'],
            ['_id' => $this->user1['profile']->id]
        );
        $fresh = $this->user('freshmember', 'Fixture', 'User', 0);

        $response = $this->sendAs('profile/update-fields', $fresh['token']);
        self::withSettingsIds($response);

        ContractAssert::matches($this->fixture('profile/update-fields'), $response);
    }

    /**
     * Entry types of the report on a profile, oldest first.
     *
     * @return list<string>
     */
    private function entryTypes(string $profileId): array
    {
        $types = $this->db()->get_col(
            $this->db()->prepare(
                'SELECT e.report_type FROM %i AS e JOIN %i AS r ON r._id = e.report_id
                WHERE r.target_id = %s AND r.target_type = %s ORDER BY e.created_at, e._id',
                $this->table(TableRegistry::REPORT_ENTRIES),
                $this->table(TableRegistry::REPORTS),
                $profileId,
                'profile'
            )
        );

        return array_map('strval', $types);
    }

    /**
     * Sets the post's own `interaction.allow_bookmarks`.
     */
    private function bookmarksAllowed(bool $allowed): void
    {
        $this->db()->update(
            $this->table(TableRegistry::POSTS),
            ['config' => (string) wp_json_encode(['interaction' => ['allow_bookmarks' => $allowed]])],
            ['_id' => $this->post->id]
        );
    }
}
