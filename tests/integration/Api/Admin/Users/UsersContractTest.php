<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Users;

use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Tests\Contract\Harness\Fixture;
use Quelora\Comments\Tests\Contract\Harness\Normalizer;
use Quelora\Comments\Tests\Integration\Api\Admin\Moderation\ModerationTestCase;

/**
 * U1 `GET /client/users` (specs/admin-api.md §3.3) against the golden fixtures, on the scenario they were recorded on.
 *
 * Documented differences, applied to the expected bodies (asListed):
 * - The recordings list a third profile, `user`, without `author`: the reference created it when the
 *   `public/comments/create-invalid-token` case wrote with an invalid token. The port refuses that request (401,
 *   specs/public-api.md), so the profile does not exist and the totals are one lower.
 *   The ids are numbered again without its own (renumbered).
 * - ProfileRow's differences (ProfileBanContractTest): no sub-document ids in the settings, `location` null (absent
 *   in the recording for profiles created by registration; geolocation is out of scope), `followersCount` 0
 *   (followers are version 2).
 */
final class UsersContractTest extends ModerationTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        // As recorded: the second member registered after the first, and the scenario's likes, bookmark, share and
        // notification setting reached the counters and settings of the profiles.
        $profiles = $this->table(TableRegistry::PROFILES);
        $this->db()->update($profiles, [
            'likesCount' => 2,
            'bookmarksCount' => 1,
            'sharesCount' => 1,
            'settings_notifications_email' => 0,
        ], ['_id' => $this->user1['profile']->id]);
        $this->db()->update($profiles, [
            'likesCount' => 1,
            'created_at' => SqlDateTime::fromMilliseconds(
                SqlDateTime::toMilliseconds($this->user1['profile']->createdAt) + 1000
            ),
        ], ['_id' => $this->user2['profile']->id]);
    }

    public function test_the_list_answers_as_recorded(): void
    {
        $this->assertAdminRecorded('client/users', static fn (Fixture $f) => self::asListed($f));
    }

    public function test_the_search_answers_as_recorded(): void
    {
        $this->assertAdminRecorded('client/users-search', static fn (Fixture $f) => self::asListed($f));
    }

    public function test_the_sort_by_name_answers_as_recorded(): void
    {
        $this->assertAdminRecorded('client/users-sort-name', static fn (Fixture $f) => self::asListed($f));
    }

    public function test_a_request_without_cid_names_the_site(): void
    {
        $fixture = $this->adminFixture('client/users-missing-cid');

        $response = $this->sendAdmin('client/users-missing-cid');

        // §0.3: an absent cid names the site (the original answered 400 `Client ID is required`).
        $this->assertSame(400, $fixture->status, 'The recording refused it.');
        $this->assertSame(200, $response->status);
        $this->assertSame(2, $response->body->data->pagination->totalItems);
    }

    public function test_another_cid_is_refused(): void
    {
        $response = $this->admin('GET', '/client/users', ['cid' => 'QU-ABCDEFGH-IJKLM']);

        $this->assertSame(403, $response->get_status());
        $this->assertSame(['success' => false, 'error' => 'Access denied'], $response->get_data());
    }

    /**
     * The recorded list without the profile the port never creates, each profile as ProfileRow.
     */
    private static function asListed(Fixture $fixture): void
    {
        $data = $fixture->responseBody->data;
        $data->users = array_values(array_filter(
            $data->users,
            static fn (object $user): bool => isset($user->author)
        ));
        foreach ($data->users as $user) {
            unset($user->settings->privacy->_id, $user->settings->session->_id);
            $user->location = null;
            $user->followersCount = 0;
        }
        $data->pagination->totalItems = count($data->users);
        $fixture->responseBody = self::renumbered($fixture->responseBody);
    }

    /**
     * A normalized body with its `<oid:n>` placeholders numbered again in the order the normalizer meets them, as
     * the port's answer is: the placeholders become ids again and the body is normalized anew.
     */
    private static function renumbered(mixed $body): mixed
    {
        $json = (string) preg_replace_callback(
            '/<oid:(\d+)>/',
            static fn (array $match): string => sprintf('%024x', (int) $match[1]),
            (string) wp_json_encode($body)
        );

        return (new Normalizer())->normalize(json_decode($json, false));
    }
}
