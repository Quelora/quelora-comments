<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Moderation;

use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Tests\Contract\Harness\Fixture;

/**
 * M5 `PATCH /client/users/:author/ban` and M6 `.../unban` (specs/admin-api.md §3.2) against the golden fixtures.
 * The recorded answers carry the whole profile document (Defect D8); the port answers the users list's projection
 * (U1 `ProfileRow`), so the expected profile is the recorded one reduced to it.
 */
final class ProfileBanContractTest extends ModerationTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        // As recorded: the second member had liked one comment (the scenario's like row).
        $this->db()->update(
            $this->table(TableRegistry::PROFILES),
            ['likesCount' => 1],
            ['_id' => $this->user2['profile']->id]
        );
    }

    public function test_ban_and_unban_answer_the_profile_row(): void
    {
        $this->assertAdminRecorded('client/users-ban', static fn (Fixture $f) => self::asProfileRow($f));
        $this->assertTrue($this->isBanned($this->user2['profile']->id));

        $this->assertAdminRecorded('client/users-unban', static fn (Fixture $f) => self::asProfileRow($f));
        $this->assertFalse($this->isBanned($this->user2['profile']->id));
    }

    public function test_an_unknown_author_answers_as_recorded(): void
    {
        $this->assertAdminRecorded('client/users-ban-unknown');
    }

    public function test_a_request_without_cid_names_the_site(): void
    {
        $fixture = $this->adminFixture('client/users-ban-missing-cid');

        $response = $this->sendAdmin('client/users-ban-missing-cid');

        // §0.3: an absent cid names the site (the original answered 400 `Client ID required`).
        $this->assertSame(400, $fixture->status, 'The recording refused it.');
        $this->assertSame(200, $response->status);
        $this->assertTrue($this->isBanned($this->user2['profile']->id));
    }

    public function test_another_cid_is_refused(): void
    {
        $response = $this->admin('PATCH', '/client/users/' . $this->vars['AUTHOR_2'] . '/ban', [
            'cid' => 'QU-ABCDEFGH-IJKLM',
        ]);

        $this->assertSame(403, $response->get_status());
        $this->assertSame(['success' => false, 'error' => 'Access denied'], $response->get_data());
        $this->assertFalse($this->isBanned($this->user2['profile']->id));
    }

    /**
     * The recorded profile document reduced to `ProfileRow` (Defect D8): no password hash, trust, block count,
     * deletion and verification flags, activity date, geolocation history or version key; no sub-document ids in
     * the settings; `location` null (geolocation is out of scope). `followersCount` is 0: followers are version 2
     * (specs/data-model.md §12.3), and the recording had one.
     */
    private static function asProfileRow(Fixture $fixture): void
    {
        $profile = $fixture->responseBody->data;
        $dropped = ['trust', 'password', 'blockedCount', 'isDeleted', 'isVerified', 'lastActivityDate', 'geoHistory'];
        foreach ([...$dropped, '__v'] as $field) {
            unset($profile->{$field});
        }
        unset($profile->settings->privacy->_id, $profile->settings->session->_id);
        $profile->location = null;
        $profile->followersCount = 0;
    }
}
