<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Profiles;

use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Tests\Contract\Harness\ContractResponse;
use Quelora\Comments\Tests\Contract\Harness\RestDispatcher;
use Quelora\Comments\Tests\Integration\Api\Public\Comments\CommentsTestCase;
use stdClass;
use WP_REST_Request;

/**
 * The comments scenario (CommentsTestCase) as the profile fixtures show it: the post carries the recorder's title,
 * link, description and type; user 1 also liked the post (after liking REPLY_ID_2), shared it and bookmarked it.
 *
 * Each fixture request is served as a separate HTTP request two seconds after the previous one: per-request memos
 * start empty, as they do on a real site, and the strict rate limit never trips.
 */
abstract class ProfilesTestCase extends CommentsTestCase
{
    /**
     * Subdocument ids the original's `settings.privacy` and `settings.session` carried (see withSettingsIds()).
     */
    private const PRIVACY_ID = 'aaaaaaaaaaaaaaaaaaaaaaaa';

    private const SESSION_ID = 'bbbbbbbbbbbbbbbbbbbbbbbb';

    public function set_up(): void
    {
        parent::set_up();
        $this->assertNotFalse($this->db()->update($this->table(TableRegistry::POSTS), [
            'title' => 'Contract fixture post',
            'link' => 'https://example.test/contract-post',
            'description' => 'Synthetic post for contract fixtures.',
            'type' => 'article',
        ], ['_id' => $this->post->id]));

        $user1 = $this->user1['profile']->id;
        // The post like is the newest of user 1's likes.
        $this->db()->query(
            $this->db()->prepare(
                'UPDATE %i SET created_at = %s WHERE fk_type = %s',
                $this->table(TableRegistry::PROFILE_LIKES),
                SqlDateTime::fromMilliseconds($this->clock->now - 60000),
                'comment'
            )
        );
        $this->like($this->user1['profile'], 'post', $this->post->id);
        $this->row(TableRegistry::PROFILE_SHARES, $user1, $this->post->id);
        $this->row(TableRegistry::PROFILE_BOOKMARKS, $user1, $this->post->id);
        $this->addToProfile($user1, 'likesCount', 2);
        $this->addToProfile($user1, 'sharesCount', 1);
        $this->addToProfile($user1, 'bookmarksCount', 1);
        $this->addToProfile($this->user2['profile']->id, 'likesCount', 1);
        // The second user's comment was written before their reply when the fixtures were recorded.
        $this->updateComment(
            'COMMENT_ID_2',
            ['created_at' => SqlDateTime::fromMilliseconds($this->clock->now - 48 * 60000)]
        );

        $this->vars += ['AUTHOR' => $this->user1['profile']->author, 'AUTHOR_2' => $this->user2['profile']->author];
    }

    /**
     * {@inheritDoc}
     */
    protected function send(string $case, array $headers = []): ContractResponse
    {
        $this->nextRequest();

        return parent::send($case, $headers);
    }

    /**
     * Serves the next request as a new HTTP request, two seconds later.
     */
    protected function nextRequest(): void
    {
        $this->clock->advance(2001);
        $this->newRequest();
    }

    /**
     * Dispatches a fixture's request as another member, or with files attached (`multipart` fixtures).
     *
     * @param string                              $token The session of the fixture's `user`.
     * @param array<string, array<string, mixed>> $files `$_FILES` entries by field name.
     */
    protected function sendAs(string $case, string $token, array $files = []): ContractResponse
    {
        $this->nextRequest();
        $prepare = static function (WP_REST_Request $request) use ($token, $files): void {
            $request->set_header('Authorization', 'Bearer ' . $token);
            if ([] !== $files) {
                $request->set_file_params($files);
            }
        };

        return (new RestDispatcher(['user' => $prepare, 'user2' => $prepare]))
            ->dispatch($this->fixture($case), $this->vars, ['X-Client-Id' => self::CLIENT_ID]);
    }

    /**
     * The original's settings subdocuments carried an `_id` the port does not send (specs/public-api.md §6,
     * "settings structure"); adds stand-ins so the rest of the recorded profile is compared.
     */
    protected static function withSettingsIds(ContractResponse $response): void
    {
        $profile = $response->body->profile ?? null;
        if ($profile instanceof stdClass && isset($profile->settings)) {
            $profile->settings->privacy->_id = self::PRIVACY_ID;
            $profile->settings->session->_id = self::SESSION_ID;
        }
    }

    /**
     * A row of a profile's list of posts (shares, bookmarks), created now.
     */
    protected function row(string $table, string $profileId, string $postId): string
    {
        $id = substr(hash('sha256', $table . $profileId . $postId . $this->clock->now), 0, 24);
        // Explicit formats: wpdb formats a column named `post_id` as %d (WordPress's own postmeta.post_id).
        $this->assertNotFalse($this->db()->insert($this->table($table), [
            '_id' => $id,
            'profile_id' => $profileId,
            'post_id' => $postId,
            'created_at' => SqlDateTime::fromMilliseconds($this->clock->now),
        ], ['%s', '%s', '%s', '%s']));

        return $id;
    }

    /**
     * Sets a profile's `showActivity`.
     */
    protected function showActivity(string $profileId, string $audience): void
    {
        $this->db()->update(
            $this->table(TableRegistry::PROFILES),
            ['settings_privacy_showActivity' => $audience],
            ['_id' => $profileId]
        );
    }

    /**
     * A request of user 1 outside the fixtures, as a new HTTP request.
     *
     * @param array<string, mixed>|null $body JSON body.
     * @return array{status: int, body: mixed}
     */
    protected function call(string $method, string $path, ?array $body = null, ?string $token = null): array
    {
        $this->nextRequest();
        $response = $this->dispatch(
            $method,
            $path,
            ['Authorization' => 'Bearer ' . ($token ?? $this->user1['token'])],
            $body
        );

        return ['status' => $response->get_status(), 'body' => $this->body($response)];
    }
}
