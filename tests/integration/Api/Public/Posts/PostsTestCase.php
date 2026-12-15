<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Posts;

use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Counters;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileSettings;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Tests\Contract\Harness\ContractAssert;
use Quelora\Comments\Tests\Contract\Harness\ContractResponse;
use Quelora\Comments\Tests\Contract\Harness\RestDispatcher;
use Quelora\Comments\Tests\Integration\Api\Public\PublicRoutesTestCase;
use stdClass;
use WP_REST_Request;

/**
 * The scenario the posts fixtures were recorded on (by the fixture recorder), rebuilt in the database:
 *
 * - ENTITY: a published post with two visible comments, two replies and a nested reply (`commentCount` 5), and a
 *   deleted comment. COMMENT_ID (user 1) was edited, has 2 replies and a like by user 2. COMMENT_ID_2 (user 2) is
 *   newer. REPLY_ID (user 1) and REPLY_ID_2 (user 2, liked by user 1) answer COMMENT_ID; NESTED_REPLY_ID (user 1)
 *   answers REPLY_ID_2.
 * - ENTITY_2: a published post without comments.
 * - Users 1 and 2, "fixtureone" and "fixturetwo", with tokens and profiles.
 *
 * Comment times are relative to the test clock, so hot scores are known exactly.
 */
abstract class PostsTestCase extends PublicRoutesTestCase
{
    protected const UNKNOWN_ID = 'f00df00df00df00df00df00d';

    /**
     * Fixture variables (`{{NAME}}`) for RestDispatcher.
     *
     * @var array<string, string>
     */
    protected array $vars = [];

    /**
     * Comment rows by fixture name, as inserted.
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $rows = [];

    protected PostRecord $post;

    protected PostRecord $post2;

    /** @var array{userId: int, token: string, profile: ProfileRecord} */
    protected array $user1;

    /** @var array{userId: int, token: string, profile: ProfileRecord} */
    protected array $user2;

    private int $sequence = 0;

    public function set_up(): void
    {
        parent::set_up();
        // The scenario's comments span the 50 minutes before the clock, and the recordings have them on one day (the
        // per-day statistics of users-stats). Just after midnight (UTC) they would cross into the day before: move the
        // clock, and the token clock with it, to 01:00 of the day.
        $sinceMidnight = $this->clock->now % 86_400_000;
        if ($sinceMidnight < 3_600_000) {
            $shift = 3_600_000 - $sinceMidnight;
            $this->clock->advance($shift);
            $this->now += intdiv($shift, 1000);
        }
        $this->post = $this->publishedPost('Contract fixture post');
        $this->post2 = $this->publishedPost('Second contract fixture post');
        $this->user1 = $this->user('fixtureone', 'Fixture', 'User', 4);
        $this->user2 = $this->user('fixturetwo', 'Fixture', 'Second', 2);

        $minute = 60000;
        $this->comment('COMMENT_ID', $this->user1, 'Contract fixture comment (edited)', -50 * $minute, [
            'updated' => -40 * $minute,
            'likes' => 1,
            'replies' => 2,
        ]);
        $this->comment('REPLY_ID', $this->user1, 'Contract fixture reply', -45 * $minute, ['parent' => 'COMMENT_ID']);
        $this->comment('REPLY_ID_2', $this->user2, 'Contract fixture reply from the second user', -44 * $minute, [
            'parent' => 'COMMENT_ID',
            'likes' => 1,
            'replies' => 1,
        ]);
        $this->comment('NESTED_REPLY_ID', $this->user1, 'Contract fixture nested reply', -43 * $minute, [
            'parent' => 'REPLY_ID_2',
        ]);
        $this->comment('COMMENT_ID_2', $this->user2, 'Contract fixture comment from the second user', -30 * $minute);
        $this->comment('DELETE_ID', $this->user1, 'Deleted by its author', -20 * $minute, ['visible' => false]);
        $this->like($this->user2['profile'], 'comment', $this->vars['COMMENT_ID']);
        $this->like($this->user1['profile'], 'comment', $this->vars['REPLY_ID_2']);
        $this->db()->update(
            $this->table(TableRegistry::POSTS),
            ['commentCount' => 5],
            ['_id' => $this->post->id]
        );

        $this->vars += [
            'ENTITY' => $this->post->entity,
            'ENTITY_2' => $this->post2->entity,
            'UNKNOWN_ID' => self::UNKNOWN_ID,
        ];
    }

    /**
     * Dispatches a fixture's request with the scenario's variables, tokens and client id.
     *
     * @param array<string, string> $headers
     */
    protected function send(string $case, array $headers = []): ContractResponse
    {
        $fixture = $this->fixture($case);
        $headers += str_contains($case, 'missing-client-id') ? [] : ['X-Client-Id' => self::CLIENT_ID];

        return $this->dispatcher()->dispatch($fixture, $this->vars, $headers);
    }

    /**
     * Asserts that a case answers as recorded, after the expected differences were applied to the response.
     *
     * @param (callable(ContractResponse): void)|null $adjust Undoes the documented differences.
     */
    protected function assertRecorded(string $case, ?callable $adjust = null): ContractResponse
    {
        $response = $this->send($case);
        if (null !== $adjust) {
            $adjust($response);
        }
        ContractAssert::matches($this->fixture($case), $response);

        return $response;
    }

    /**
     * Decisions D26 and D90: checks every comment's `rankingScore` against the hot score of its row at the test
     * clock, then sets it to 0, the stored score the original sent (its decay job never ran while recording).
     *
     * @param list<stdClass> $comments Comment objects, with nested `replies.list` when present.
     */
    protected function assertHotScores(array $comments): void
    {
        foreach ($comments as $comment) {
            $row = $this->rowById((string) $comment->_id);
            $this->assertEqualsWithDelta(
                $this->hot((int) $row['likesCount'], (int) $row['repliesCount'], (string) $row['created_at']),
                $comment->rankingScore,
                1e-9,
                'rankingScore of ' . $comment->_id
            );
            $comment->rankingScore = 0;
            if (isset($comment->replies->list)) {
                $this->assertHotScores($comment->replies->list);
            }
        }
    }

    /**
     * The hot score of specs/services.md §11.1 at the test clock, with no trust, and with the baseline of 1 that
     * decision D90 adds to the signal.
     */
    protected function hot(int $likes, int $replies, string $createdAt, float $trust = 0.0): float
    {
        $hours = max(0, ($this->clock->now - SqlDateTime::toMilliseconds($createdAt)) / 3_600_000);

        return (1 + $likes * 1.5 + $replies * 2 + log10(max($trust, 0) + 1)) / pow($hours + 2, 1.8);
    }

    /**
     * Inserts a comment row with exact counters (no counter side effects).
     *
     * @param array{userId: int, token: string, profile: ProfileRecord} $user
     * @param array{parent?: string, updated?: int, likes?: int, replies?: int, visible?: bool, trust?: float} $with
     *        `parent` is a fixture name; times are milliseconds relative to the test clock.
     */
    protected function comment(string $name, array $user, string $text, int $created, array $with = []): string
    {
        $createdMs = $this->clock->now + $created;
        // Time-ordered ids, like ObjectIds: the creation second, then a sequence (or the id a test gives).
        $id = $with['id'] ?? sprintf('%08x%016x', intdiv($createdMs, 1000), ++$this->sequence);
        $parent = isset($with['parent']) ? $this->vars[$with['parent']] : null;
        $root = null === $parent ? $id : (string) ($this->rowById($parent)['root']);
        $row = [
            '_id' => $id,
            'post' => $this->post->id,
            'entity' => $this->post->entity,
            'parent' => $parent,
            'root' => $root,
            'profile_id' => $user['profile']->id,
            'author' => $user['profile']->author,
            'text' => $text,
            'language' => 'es',
            'repliesCount' => $with['replies'] ?? 0,
            'likesCount' => $with['likes'] ?? 0,
            'visible' => ($with['visible'] ?? true) ? 1 : 0,
            'trust_snapshot_level' => 1,
            'trust_snapshot_initial_score' => $with['trust'] ?? 0.0,
            'hasAudio' => 0,
            'ranking_score' => 0,
            'created_at' => SqlDateTime::fromMilliseconds($createdMs),
            'updated_at' => SqlDateTime::fromMilliseconds($this->clock->now + ($with['updated'] ?? $created)),
        ];
        // Explicit formats: wpdb formats a column named `parent` as %d (WordPress's own term_taxonomy.parent).
        $formats = array_fill(0, count($row), '%s');
        $this->assertNotFalse($this->db()->insert($this->table(TableRegistry::COMMENTS), $row, $formats));
        $this->rows[$name] = $row;
        $this->vars[$name] = $id;

        return $id;
    }

    /**
     * Stores a like row (without counter side effects).
     */
    protected function like(ProfileRecord $profile, string $type, string $targetId): void
    {
        $this->assertNotFalse($this->db()->insert($this->table(TableRegistry::PROFILE_LIKES), [
            '_id' => substr(hash('sha256', $profile->id . $type . $targetId), 0, 24),
            'profile_id' => $profile->id,
            'fk_id' => $targetId,
            'fk_type' => $type,
            'created_at' => SqlDateTime::fromMilliseconds($this->clock->now),
        ]));
    }

    /**
     * The stored row of a comment.
     *
     * @return array<string, mixed>
     */
    protected function rowById(string $id): array
    {
        $row = $this->db()->get_row(
            $this->db()->prepare('SELECT * FROM %i WHERE _id = %s', $this->table(TableRegistry::COMMENTS), $id),
            ARRAY_A
        );
        $this->assertIsArray($row, 'Comment ' . $id);

        return $row;
    }

    /**
     * The stored post, as it is now.
     */
    protected function reload(PostRecord $post): PostRecord
    {
        $stored = $this->posts()->findById($post->id);
        $this->assertNotNull($stored);

        return $stored;
    }

    protected function posts(): PostRepository
    {
        $tables = new TableRegistry($this->db()->prefix);

        return new PostRepository($this->db(), $tables, new Counters($this->db(), $tables), $this->clock);
    }

    protected function table(string $base): string
    {
        return (new TableRegistry($this->db()->prefix))->name($base);
    }

    /**
     * A published post of an enabled type; its Quelora post is created on publish (decision D73).
     */
    protected function publishedPost(string $title): PostRecord
    {
        $wpPostId = self::factory()->post->create(['post_title' => $title, 'post_status' => 'publish']);
        $post = $this->posts()->findByEntity(EntityId::fromPostId($wpPostId));
        $this->assertNotNull($post);

        return $post;
    }

    /**
     * A WordPress user with a token and the profile the fixtures show.
     *
     * @return array{userId: int, token: string, profile: ProfileRecord}
     */
    protected function user(string $name, string $given, string $family, int $comments): array
    {
        $userId = self::factory()->user->create();
        $token = $this->mint($userId);
        wp_set_current_user(0);
        $now = SqlDateTime::fromMilliseconds($this->clock->now - 86_400_000);
        $profile = new ProfileRecord(
            substr(hash('sha256', 'profile-' . $userId), 0, 24),
            hash('sha256', (string) $userId),
            $name,
            $now,
            $now,
            $now,
            $now,
            $now,
            givenName: $given,
            familyName: $family,
            locale: 'en',
            commentsCount: $comments,
            wpUserId: $userId,
            // The recorded members had push on, the cloud's default; since D141 a profile starts with it off.
            settings: new ProfileSettings(notificationsPush: true)
        );
        (new ProfileRepository($this->db(), new TableRegistry($this->db()->prefix), $this->clock))->insert($profile);

        return ['userId' => $userId, 'token' => $token, 'profile' => $profile];
    }

    /**
     * The dispatcher with the fixtures' `user` and `user2` sessions.
     */
    private function dispatcher(): RestDispatcher
    {
        $bearer = static fn (string $token): \Closure => static function (WP_REST_Request $request) use ($token): void {
            $request->set_header('Authorization', 'Bearer ' . $token);
        };

        return new RestDispatcher([
            'user' => $bearer($this->user1['token']),
            'user2' => $bearer($this->user2['token']),
        ]);
    }
}
