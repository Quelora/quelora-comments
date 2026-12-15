<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Posts;

use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;

/**
 * `PUT /posts/{entity}/like`, `PUT /posts/{entity}/share` and `GET /posts/likes/{entity}` (specs/public-api.md
 * §4.5-§4.7) against the golden fixtures, on the site's own object cache; ReactionsContractPersistentCacheTest runs
 * the same cases on a persistent one.
 */
class ReactionsContractTest extends PostsTestCase
{
    public function test_a_like_toggles(): void
    {
        $this->assertRecorded('posts/like');
        $this->assertRecorded('posts/like-removed');
        $this->assertRecorded('posts/like-again');

        $this->assertSame(1, $this->reload($this->post)->likesCount);
        $this->assertSame(1, $this->profileCounter($this->user1['profile']->id, 'likesCount'));
    }

    public function test_like_errors_answer_as_recorded(): void
    {
        foreach (['like-unauthenticated', 'like-invalid-entity', 'like-unknown-entity'] as $case) {
            $this->assertRecorded('posts/' . $case);
        }
    }

    public function test_an_invalid_token_answers_401_and_counts_nothing(): void
    {
        // Decision D4: the original counted the like for an anonymous profile (recorded as a 200, a defect).
        $response = $this->send('posts/like-invalid-token', ['Authorization' => 'Bearer not-a-valid-token']);

        $this->assertSame(200, $this->fixture('posts/like-invalid-token')->status);
        $this->assertSame(401, $response->status);
        $this->assertEquals((object) ['message' => 'Invalid or expired token.'], $response->body);
        $this->assertSame(0, $this->reload($this->post2)->likesCount);
    }

    public function test_every_share_counts(): void
    {
        $this->assertRecorded('posts/share');

        $second = $this->send('posts/share');

        $this->assertSame(2, $second->body->sharesCount);
        $this->assertSame(2, $this->reload($this->post)->sharesCount);
        $this->assertSame(2, $this->profileCounter($this->user1['profile']->id, 'sharesCount'));
    }

    public function test_share_errors_answer_as_recorded(): void
    {
        foreach (['share-invalid-entity', 'share-unknown-entity', 'share-unauthenticated'] as $case) {
            $this->assertRecorded('posts/' . $case);
        }
    }

    public function test_the_likers_list_shows_who_liked_the_post(): void
    {
        // Stored directly: liking through the API would also refresh user 1's avatar from WordPress, and the
        // recorded users had none.
        $this->like($this->user1['profile'], 'post', $this->post->id);
        $this->db()->update($this->table(TableRegistry::POSTS), ['likesCount' => 1], ['_id' => $this->post->id]);

        $this->assertRecorded('posts/likes');
    }

    public function test_likers_errors_answer_as_recorded(): void
    {
        foreach (['likes-unauthenticated', 'likes-invalid-entity', 'likes-unknown-entity'] as $case) {
            $this->assertRecorded('posts/' . $case);
        }
    }

    public function test_a_reader_without_a_profile_gets_no_follow_flags(): void
    {
        $this->send('posts/like');
        $reader = self::factory()->user->create();
        $token = $this->mint($reader);
        wp_set_current_user(0);

        $bearer = ['Authorization' => 'Bearer ' . $token];
        $response = $this->dispatch('GET', '/posts/likes/' . $this->post->entity, $bearer);

        $this->assertSame(200, $response->get_status());
        $this->assertArrayNotHasKey('isFollowing', $this->body($response)['likes'][0]);
        $this->assertNull($this->profileOf($reader), 'Reading creates no profile.');
    }

    public function test_the_posts_rules_refuse_likes_and_shares(): void
    {
        // The post's own setting, then the site's default (decision D19: the effective configuration decides).
        $this->db()->update(
            $this->table(TableRegistry::POSTS),
            ['config' => '{"interaction":{"allow_likes":false}}'],
            ['_id' => $this->post->id]
        );
        (new SitePostConfigStore(new WordPressOptionStore()))->save(['interaction' => ['allow_shares' => false]]);

        $like = $this->send('posts/like');
        $share = $this->send('posts/share');

        $this->assertSame(403, $like->status);
        $this->assertEquals((object) ['message' => 'Likes are not allowed.'], $like->body);
        $this->assertSame(403, $share->status);
        $this->assertEquals((object) ['message' => 'Shares are not allowed.'], $share->body);
        $this->assertSame(0, $this->reload($this->post)->likesCount);
        $this->assertSame(0, $this->reload($this->post)->sharesCount);
    }

    public function test_a_banned_user_cannot_like_or_share(): void
    {
        // Decision D27.
        $this->db()->update(
            $this->table(TableRegistry::PROFILES),
            ['isBanned' => 1],
            ['_id' => $this->user1['profile']->id]
        );

        foreach (['posts/like', 'posts/share'] as $case) {
            $response = $this->send($case);
            $this->assertSame(403, $response->status, $case);
            $this->assertEquals((object) ['message' => 'Your account has been suspended.'], $response->body);
        }
        $this->assertSame(0, $this->reload($this->post)->likesCount);
    }

    public function test_a_closed_post_still_takes_likes_and_shares(): void
    {
        // Decision D30 closes comment creation only.
        $this->db()->update(
            $this->table(TableRegistry::POSTS),
            ['config' => '{"comment_status":"closed"}'],
            ['_id' => $this->post->id]
        );

        $this->assertSame(200, $this->send('posts/like')->status);
        $this->assertSame(200, $this->send('posts/share')->status);
    }

    public function test_a_trashed_post_takes_no_likes_or_shares(): void
    {
        // Decision D9.
        wp_trash_post((int) $this->post->wpPostId);

        $this->assertSame(404, $this->send('posts/like')->status);
        $this->assertSame(404, $this->send('posts/share')->status);
        $this->assertSame(404, $this->send('posts/likes')->status);
    }

    public function test_a_write_creates_the_post_the_backfill_has_not_reached(): void
    {
        // Decision D73: reads answer "not found", the first authenticated write creates the row.
        $wpPostId = self::factory()->post->create(['post_status' => 'publish']);
        $this->db()->delete($this->table(TableRegistry::POSTS), ['wp_post_id' => $wpPostId]);
        $this->vars['ENTITY'] = substr(hash('sha256', 'post-' . $wpPostId), 0, 24);

        $this->assertSame(404, $this->send('posts/thread-guest')->status);
        $this->assertNull($this->posts()->findByEntity($this->vars['ENTITY']));

        $this->assertRecorded('posts/like');
        $this->assertNotNull($this->posts()->findByEntity($this->vars['ENTITY']));
    }

    public function test_a_first_interaction_creates_the_profile(): void
    {
        $userId = self::factory()->user->create();
        $token = $this->mint($userId);
        wp_set_current_user(0);

        $bearer = ['Authorization' => 'Bearer ' . $token];
        $response = $this->dispatch('PUT', '/posts/' . $this->post->entity . '/like', $bearer);

        $this->assertSame(200, $response->get_status());
        $profileId = $this->profileOf($userId);
        $this->assertIsString($profileId);
        $this->assertSame(1, $this->profileCounter($profileId, 'likesCount'));
    }

    public function test_likes_and_shares_record_the_actors_own_activity(): void
    {
        $this->send('posts/like');
        $this->send('posts/like-removed');
        $this->send('posts/share');

        $rows = $this->db()->get_results(
            $this->db()->prepare(
                'SELECT action_type, target_profile_id, target_type, target_id, target_preview, references_entity
                FROM %i ORDER BY _id',
                $this->table(TableRegistry::ACTIVITIES)
            ),
            ARRAY_A
        );

        // Decision D7, specs/services.md §14.3 (self-like, self-share); removing the like records nothing.
        $expected = [
            'target_profile_id' => $this->user1['profile']->id,
            'target_type' => 'post',
            'target_id' => $this->post->id,
            'target_preview' => 'Contract fixture post...',
            'references_entity' => $this->post->entity,
        ];
        $this->assertSame([['action_type' => 'like'] + $expected, ['action_type' => 'share'] + $expected], $rows);
    }

    public function test_a_like_shows_in_the_next_thread_and_stats(): void
    {
        $before = $this->send('posts/thread-guest')->body;

        $this->send('posts/like');

        $this->assertSame(0, $before->likes);
        $this->assertSame(1, $this->send('posts/thread-guest')->body->likes, 'The post version was bumped.');
    }

    /**
     * The profile id of a WordPress user, or null.
     */
    private function profileOf(int $userId): ?string
    {
        $id = $this->db()->get_var(
            $this->db()->prepare(
                'SELECT _id FROM %i WHERE wp_user_id = %d',
                $this->table(TableRegistry::PROFILES),
                $userId
            )
        );

        return null === $id ? null : (string) $id;
    }

    /**
     * A counter of a profile, or null when the profile does not exist.
     */
    private function profileCounter(string $profileId, string $column): ?int
    {
        $value = $this->db()->get_var(
            $this->db()->prepare(
                'SELECT %i FROM %i WHERE _id = %s',
                $column,
                $this->table(TableRegistry::PROFILES),
                $profileId
            )
        );

        return null === $value ? null : (int) $value;
    }
}
