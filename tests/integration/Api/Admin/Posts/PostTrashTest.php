<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Posts;

use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use WP_REST_Request;
use WP_REST_Response;

/**
 * What the trash of the admin app means (specs/admin-api.md P4, P5; decision D9): a trashed Quelora post's comments
 * stop showing and come back on restore; the WordPress post is not touched. The WordPress trash drives the Quelora
 * one, so a post whose WordPress post is in the WordPress trash is not restored from the admin app.
 */
final class PostTrashTest extends PostRoutesTestCase
{
    public function test_trashing_hides_the_post_from_the_widget_and_leaves_the_wordpress_post_alone(): void
    {
        $moderator = $this->logIn('editor');
        [$postId, $entity] = $this->publishedPost($moderator);

        $response = $this->trash($entity);

        $this->assertSame(200, $response->get_status());
        $this->assertSame('trash', $response->get_data()['postObject']['deletion']['status']);
        $post = $this->posts()->findByEntity($entity);
        $this->assertNotNull($post);
        $this->assertSame(PostRecord::STATUS_TRASH, $post->deletionStatus);
        $this->assertSame($moderator, $post->deletionMovedByWpUserId, 'The WordPress user who trashed it is kept.');
        $this->assertNull($post->deletionMovedBy);
        $this->assertSame('publish', get_post_status($postId), 'The WordPress post stays published.');
        $this->assertSame([], $this->widgetEntities([$entity]), 'The widget no longer gets the post.');
    }

    public function test_restoring_shows_the_post_again(): void
    {
        $this->logIn('editor');
        [, $entity] = $this->publishedPost(get_current_user_id());
        $this->trash($entity);

        $response = $this->restore($entity);

        $this->assertSame(200, $response->get_status());
        $this->assertTrue($response->get_data()['success']);
        $this->assertSame('active', $response->get_data()['postObject']['deletion']['status']);
        $post = $this->posts()->findByEntity($entity);
        $this->assertNotNull($post);
        $this->assertNull($post->deletionMovedByWpUserId);
        $this->assertNull($post->deletionMovedToTrashAt);
        $this->assertSame([$entity], $this->widgetEntities([$entity]));
    }

    public function test_saving_the_wordpress_post_keeps_its_quelora_post_in_the_trash(): void
    {
        $this->logIn('editor');
        [$postId, $entity] = $this->publishedPost(get_current_user_id());
        $this->trash($entity);

        wp_update_post(['ID' => $postId, 'post_title' => 'An edited title']);

        $post = $this->posts()->findByEntity($entity);
        $this->assertNotNull($post);
        $this->assertSame(PostRecord::STATUS_TRASH, $post->deletionStatus);
        $this->assertSame('An edited title', $post->title, 'The content still follows WordPress.');
    }

    public function test_a_post_in_the_wordpress_trash_is_restored_from_there_only(): void
    {
        $this->logIn('editor');
        [$postId, $entity] = $this->publishedPost(get_current_user_id());
        wp_trash_post($postId);
        $this->assertSame(PostRecord::STATUS_TRASH, $this->posts()->findByEntity($entity)?->deletionStatus);

        $refused = $this->restore($entity);

        $this->assertSame(409, $refused->get_status());
        $this->assertFalse($refused->get_data()['success']);
        $this->assertSame($refused->get_data()['error'], $refused->get_data()['message']);
        $this->assertSame(PostRecord::STATUS_TRASH, $this->posts()->findByEntity($entity)?->deletionStatus);
        $this->assertSame(404, $this->trash($entity)->get_status(), 'It is in the trash already.');

        wp_untrash_post($postId);

        $this->assertSame(PostRecord::STATUS_ACTIVE, $this->posts()->findByEntity($entity)?->deletionStatus);
    }

    public function test_a_post_whose_wordpress_post_was_deleted_can_be_restored(): void
    {
        $this->logIn('administrator');
        [$postId, $entity] = $this->publishedPost(get_current_user_id());
        wp_delete_post($postId, true);
        $post = $this->posts()->findByEntity($entity);
        $this->assertNotNull($post);
        $this->assertSame(PostRecord::STATUS_TRASH, $post->deletionStatus, 'D9: it stays in the trash.');
        $this->assertNull($post->wpPostId);

        // Nothing brings it back on its own; a moderator may, for its comments.
        $this->assertSame(200, $this->restore($entity)->get_status());
    }

    public function test_entities_are_checked_before_anything_else(): void
    {
        $this->logIn('editor');

        $response = $this->call('PATCH', '/client/trash', ['entity' => 'F1F1F1F1F1F1F1F1F1F1F1F1', 'cid' => 'local']);

        $this->assertSame(404, $response->get_status(), 'Upper-case ids are ids.');
        $this->assertSame(400, $this->call('PATCH', '/client/trash', ['cid' => 'nope'])->get_status());
        $this->assertSame(400, $this->call('PATCH', '/client/restore', [])->get_status());
    }

    private function trash(string $entity): WP_REST_Response
    {
        return $this->call('PATCH', '/client/trash', ['entity' => $entity, 'cid' => 'local']);
    }

    private function restore(string $entity): WP_REST_Response
    {
        return $this->call('PATCH', '/client/restore', ['entity' => $entity, 'cid' => 'local']);
    }

    /**
     * The entities among these that the widget's stats route answers, as an anonymous visitor.
     *
     * @param list<string> $entities
     * @return list<string>
     */
    private function widgetEntities(array $entities): array
    {
        $user = get_current_user_id();
        wp_set_current_user(0);
        $request = new WP_REST_Request('GET', '/quelora/v1/posts/stats');
        $request->set_header('X-Client-Id', ClientId::LOCAL);
        $request->set_query_params(['entities' => (string) wp_json_encode($entities)]);
        $response = rest_do_request($request);
        wp_set_current_user($user);
        $this->assertSame(200, $response->get_status());

        return array_column($this->body($response)['posts'], 'entity');
    }
}
