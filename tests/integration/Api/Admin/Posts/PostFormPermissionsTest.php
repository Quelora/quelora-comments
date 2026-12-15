<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Posts;

use Quelora\Comments\Infrastructure\Id\EntityId;
use WP_REST_Response;

/**
 * Who may read and change a post's comment settings (decision D47, specs/admin-api.md P2, P3): whoever may edit the
 * WordPress post. An entity without a WordPress post needs `edit_posts`.
 */
final class PostFormPermissionsTest extends PostRoutesTestCase
{
    public function test_an_author_reads_and_changes_their_own_posts_settings(): void
    {
        $author = $this->logIn('author');
        [, $entity] = $this->publishedPost($author);

        $load = $this->call('GET', '/client/post/local/' . $entity . '/');
        $save = $this->save($entity, ['interaction' => ['allow_likes' => false]]);

        $this->assertSame(200, $load->get_status());
        $this->assertSame(200, $save->get_status());
        $this->assertSame(['interaction' => ['allow_likes' => false]], $this->stored($entity));
    }

    public function test_an_author_cannot_read_or_change_another_authors_post(): void
    {
        $other = self::factory()->user->create(['role' => 'author']);
        [, $entity] = $this->publishedPost($other);
        $this->logIn('author');

        $responses = [
            $this->call('GET', '/client/post/local/' . $entity . '/'),
            $this->save($entity, ['interaction' => ['allow_likes' => false]]),
        ];

        foreach ($responses as $response) {
            $this->assertForbidden($response);
        }
        $this->assertSame([], $this->stored($entity), 'Nothing is saved.');
    }

    public function test_a_moderator_without_edit_rights_is_refused(): void
    {
        $editor = self::factory()->user->create(['role' => 'editor']);
        [, $entity] = $this->publishedPost($editor);
        $moderator = self::factory()->user->create(['role' => 'subscriber']);
        (new \WP_User($moderator))->add_cap('moderate_comments');
        wp_set_current_user($moderator);
        $this->assertTrue(current_user_can('moderate_comments'));
        $this->assertFalse(current_user_can('edit_posts'));

        $this->assertForbidden($this->call('GET', '/client/post/local/' . $entity . '/'));
        $this->assertForbidden($this->save($entity, ['interaction' => ['allow_likes' => false]]));
        $this->assertForbidden($this->save('f1f1f1f1f1f1f1f1f1f1aaaa', []), 'Creating needs edit_posts.');
        $this->assertSame([], $this->stored($entity));
    }

    public function test_an_editor_changes_any_post(): void
    {
        $author = self::factory()->user->create(['role' => 'author']);
        [, $entity] = $this->publishedPost($author);
        $this->logIn('editor');

        $this->assertSame(200, $this->save($entity, ['comment_status' => 'closed'])->get_status());
        $this->assertSame(['comment_status' => 'closed'], $this->stored($entity));
    }

    public function test_a_contributor_cannot_change_a_published_post_of_their_own(): void
    {
        $contributor = $this->logIn('contributor');
        [, $entity] = $this->publishedPost($contributor);

        $this->assertForbidden($this->save($entity, ['comment_status' => 'closed']));
    }

    public function test_an_entity_without_a_wordpress_post_needs_edit_posts_only(): void
    {
        $this->logIn('author');

        $response = $this->save('f1f1f1f1f1f1f1f1f1f1bbbb', ['comment_status' => 'closed']);

        $this->assertSame(200, $response->get_status());
        $this->assertSame('Post successfully created.', $response->get_data()['message']);
    }

    public function test_the_post_found_by_its_wordpress_post_is_checked_before_its_row_exists(): void
    {
        $other = self::factory()->user->create(['role' => 'author']);
        [, $entity] = $this->publishedPost($other);
        // A post published before the plugin was active: no row until the backfill reaches it.
        global $wpdb;
        $wpdb->delete($wpdb->prefix . 'quelora_posts', ['entity' => $entity]);
        $this->logIn('author');

        $this->assertForbidden($this->save($entity, ['comment_status' => 'closed']));
        $this->assertNull($this->posts()->findByEntity($entity), 'No post is created for a refused request.');
    }

    public function test_a_row_without_a_link_is_checked_against_the_post_of_its_entity(): void
    {
        $other = self::factory()->user->create(['role' => 'author']);
        [, $entity] = $this->publishedPost($other);
        // A row saved for a post whose type was not enabled has no link to it.
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'quelora_posts', ['wp_post_id' => null], ['entity' => $entity]);
        $this->assertNull($this->posts()->findByEntity($entity)?->wpPostId);
        $this->logIn('author');

        $this->assertForbidden($this->call('GET', '/client/post/local/' . $entity . '/'));
        $this->assertForbidden($this->save($entity, ['comment_status' => 'closed']));
        $this->assertSame([], $this->stored($entity), 'Nothing is saved.');
    }

    public function test_another_authors_draft_is_refused(): void
    {
        $other = self::factory()->user->create(['role' => 'author']);
        $id = self::factory()->post->create(['post_status' => 'draft', 'post_author' => $other]);
        $entity = EntityId::fromPostId($id);
        $this->logIn('contributor');

        $this->assertForbidden($this->call('GET', '/client/post/local/' . $entity . '/'));
        $this->assertForbidden($this->save($entity, ['comment_status' => 'closed']));
        $this->assertNull($this->posts()->findByEntity($entity), 'No post is created for a refused request.');
    }

    public function test_an_author_changes_their_own_draft(): void
    {
        $author = $this->logIn('author');
        $id = self::factory()->post->create(['post_status' => 'draft', 'post_author' => $author]);

        $response = $this->save(EntityId::fromPostId($id), ['comment_status' => 'closed']);

        $this->assertSame(200, $response->get_status());
    }

    public function test_visitors_and_requests_without_the_nonce_are_refused(): void
    {
        $this->assertSame(401, $this->save('f1f1f1f1f1f1f1f1f1f1cccc', [])->get_status());
    }

    /**
     * Sends P3 for the entity with this configuration.
     *
     * @param array<string, mixed> $config
     */
    private function save(string $entity, array $config): WP_REST_Response
    {
        return $this->call('PUT', '/client/upsert-post', ['cid' => 'local', 'entity' => $entity, 'config' => $config]);
    }

    /**
     * The stored overrides of the post with this entity.
     *
     * @return array<mixed>
     */
    private function stored(string $entity): array
    {
        $post = $this->posts()->findByEntity($entity);
        $this->assertNotNull($post);

        return $post->config;
    }

    private function assertForbidden(WP_REST_Response $response, string $message = ''): void
    {
        $this->assertSame(403, $response->get_status(), $message);
        $this->assertSame('rest_forbidden', $response->get_data()['code'] ?? null, $message);
    }
}
