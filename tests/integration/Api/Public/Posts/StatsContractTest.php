<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Posts;

use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Contract\Harness\ContractResponse;

/**
 * `GET /posts/stats` (specs/public-api.md §4.4) against the golden fixtures.
 *
 * The recorded tenant's post defaults had a 300-minute edit window; the site gets the same. One difference applies
 * to every item: `liveMode` is the configuration's "off" object, where the cloud's sync left `false` (§4.4 port
 * notes accept either; the widget reads only `isLiveActive`).
 */
final class StatsContractTest extends PostsTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        (new SitePostConfigStore(new WordPressOptionStore()))->save(['editing' => ['edit_time_limit' => 300]]);
    }

    public function test_a_guest_gets_the_posts_found_and_nothing_for_unknown_entities(): void
    {
        // Recorded on posts nobody had interacted with yet.
        $this->vars['ENTITY'] = $this->publishedPost('Untouched post')->entity;

        $this->assertRecorded('posts/stats-guest', fn (ContractResponse $response) => $this->liveModeOff($response));
    }

    public function test_a_user_gets_their_like_and_bookmark(): void
    {
        $this->db()->update(
            $this->table(TableRegistry::POSTS),
            ['likesCount' => 1, 'sharesCount' => 1],
            ['_id' => $this->post->id]
        );
        $this->like($this->user1['profile'], 'post', $this->post->id);
        $this->bookmark($this->user1['profile']->id, $this->post->id);

        $this->assertRecorded('posts/stats-user', fn (ContractResponse $response) => $this->liveModeOff($response));
    }

    public function test_invalid_requests_answer_as_recorded(): void
    {
        foreach (['missing-entities', 'invalid-json', 'empty-array', 'limit-exceeded'] as $case) {
            $this->assertRecorded('posts/stats-' . $case);
        }
    }

    public function test_a_malformed_entity_answers_400_instead_of_the_databases_500(): void
    {
        // §4.4 port notes: the original's CastError (recorded as a 500) becomes a validation error.
        $response = $this->send('posts/stats-invalid-entity');

        $this->assertSame(500, $this->fixture('posts/stats-invalid-entity')->status);
        $this->assertSame(400, $response->status);
        $this->assertEquals((object) ['message' => 'Invalid entity ID.'], $response->body);
    }

    public function test_forty_entities_are_accepted(): void
    {
        $entities = [$this->post->entity];
        for ($i = 1; $i < 40; ++$i) {
            $entities[] = sprintf('f2f2f2f2f2f2f2f2f2f2%04d', $i);
        }

        $response = $this->dispatch('GET', '/posts/stats?entities=' . rawurlencode((string) wp_json_encode($entities)));

        $this->assertSame(200, $response->get_status());
        $this->assertSame([$this->post->entity], array_column($this->body($response)['posts'], 'entity'));
    }

    public function test_items_follow_the_requested_order_and_repeat_nothing(): void
    {
        $entities = [$this->post2->entity, $this->post->entity, $this->post2->entity];

        $response = $this->dispatch('GET', '/posts/stats?entities=' . rawurlencode((string) wp_json_encode($entities)));

        $this->assertSame(
            [$this->post2->entity, $this->post->entity],
            array_column($this->body($response)['posts'], 'entity')
        );
    }

    public function test_an_invalid_mapping_is_rejected_and_a_valid_one_ignored(): void
    {
        $entities = rawurlencode((string) wp_json_encode([$this->post->entity]));

        $invalid = $this->dispatch('GET', '/posts/stats?entities=' . $entities . '&mapping=%7Bnot');
        $valid = $this->dispatch('GET', '/posts/stats?entities=' . $entities . '&mapping=%7B%7D');

        $this->assertSame(400, $invalid->get_status());
        $this->assertSame(['message' => 'Invalid format.'], $this->body($invalid));
        $this->assertSame(200, $valid->get_status());
    }

    public function test_trashed_posts_are_left_out(): void
    {
        // Decision D9 (and §4.4's recommendation): a trashed post's interactions stop showing.
        wp_trash_post((int) $this->post->wpPostId);
        $entities = rawurlencode((string) wp_json_encode([$this->post->entity, $this->post2->entity]));

        $response = $this->dispatch('GET', '/posts/stats?entities=' . $entities);

        $this->assertSame([$this->post2->entity], array_column($this->body($response)['posts'], 'entity'));
    }

    public function test_the_config_is_the_posts_over_the_sites_over_the_defaults(): void
    {
        // Decision D19: a post overrides only the fields it sets.
        (new SitePostConfigStore(new WordPressOptionStore()))->save(['interaction' => ['allow_shares' => false]]);
        $this->db()->update(
            $this->table(TableRegistry::POSTS),
            ['config' => '{"comment_status":"closed","limits":{"comment_text":500}}'],
            ['_id' => $this->post->id]
        );
        $entities = rawurlencode((string) wp_json_encode([$this->post->entity]));

        $config = $this->body($this->dispatch('GET', '/posts/stats?entities=' . $entities))['posts'][0]['config'];

        $this->assertSame('closed', $config['comment_status']);
        $this->assertSame(['comment_text' => 500, 'reply_text' => 200], $config['limits']);
        $this->assertFalse($config['interaction']['allow_shares']);
        $this->assertTrue($config['interaction']['allow_likes']);
        $this->assertSame(300, $config['editing']['edit_time_limit']);
    }

    public function test_reading_stats_creates_no_post(): void
    {
        $wpPostId = self::factory()->post->create(['post_status' => 'publish']);
        $this->db()->delete($this->table(TableRegistry::POSTS), ['wp_post_id' => $wpPostId]);
        $entity = substr(hash('sha256', 'post-' . $wpPostId), 0, 24);

        $response = $this->dispatch('GET', '/posts/stats?entities=' . rawurlencode('["' . $entity . '"]'));

        $this->assertSame([], $this->body($response)['posts']);
        $this->assertNull($this->posts()->findByEntity($entity), 'Decision D73: reads never create posts.');
    }

    /**
     * Checks that every item's `liveMode` is the "off" object, then puts back the recorded `false`; and takes out the
     * plugin's `audio`, off by default (a documented difference).
     */
    private function liveModeOff(ContractResponse $response): void
    {
        foreach ($response->body->posts as $item) {
            $this->assertEquals(
                (object) ['isLiveActive' => false, 'startTime' => null, 'maxClients' => 300],
                $item->config->liveMode
            );
            $item->config->liveMode = false;
            // Stage 11.3 (plan specs/audio-comments.md §3.2): each post's effective audio settings, off by default;
            // the cloud's stats have none.
            $this->assertEquals(
                (object) [
                    'save_comment_audio' => false,
                    'enable_mic_transcription' => false,
                    'max_recording_seconds' => 60,
                    'bitrate' => 16000,
                ],
                $item->config->audio
            );
            unset($item->config->audio);
        }
    }

    private function bookmark(string $profileId, string $postId): void
    {
        $this->db()->insert($this->table(TableRegistry::PROFILE_BOOKMARKS), [
            '_id' => substr(hash('sha256', 'bookmark' . $profileId . $postId), 0, 24),
            'profile_id' => $profileId,
            'post_id' => $postId,
            'created_at' => SqlDateTime::fromMilliseconds($this->clock->now),
        ], ['%s', '%s', '%s', '%s']); // wpdb would format `post_id` as %d (WordPress's postmeta column).
    }
}
