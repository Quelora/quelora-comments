<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Domain\Posts;

use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;

/**
 * Covers the post callbacks the plugin registers, through the WordPress functions that fire them: creation on
 * publish (decision D73), the trash lifecycle of decision D9 and the content refresh after a save.
 */
final class PostHooksTest extends PostTestCase
{
    public function tear_down(): void
    {
        unregister_post_type('quelora_product');
        parent::tear_down();
    }

    public function test_publishing_a_post_of_an_enabled_type_creates_its_quelora_post(): void
    {
        $id = $this->wpPost(['post_title' => 'Fresh', 'tags_input' => ['alpha']]);

        $post = $this->posts()->findByEntity(EntityId::fromPostId($id));

        $this->assertNotNull($post);
        $this->assertSame($id, $post->wpPostId);
        $this->assertSame('Fresh', $post->title);
        $this->assertSame(['alpha'], $post->metadata['tags'] ?? null, 'Terms saved with the post are seen.');
        $this->assertSame([], $post->config);
        $this->assertTrue($this->hasRow($this->wpPost(['post_type' => 'page'])), 'Pages are enabled by default.');
    }

    public function test_a_draft_gets_its_quelora_post_when_it_is_published(): void
    {
        $id = $this->wpPost(['post_status' => 'draft']);
        $this->assertFalse($this->hasRow($id));

        wp_publish_post($id);

        $this->assertTrue($this->hasRow($id));
    }

    public function test_a_scheduled_post_gets_its_quelora_post_when_it_goes_live(): void
    {
        $id = $this->wpPost(['post_status' => 'future', 'post_date' => gmdate('Y-m-d H:i:s', time() + 3600)]);
        $this->assertFalse($this->hasRow($id));

        // What WP-Cron's publish_future_post() does when the time comes.
        wp_publish_post($id);

        $this->assertTrue($this->hasRow($id));
    }

    public function test_drafts_private_posts_and_disabled_types_get_none(): void
    {
        register_post_type('quelora_product', ['public' => true]);
        update_option(OptionNames::POST_TYPES, ['post']);

        $ids = [
            $this->wpPost(['post_status' => 'draft']),
            $this->wpPost(['post_status' => 'pending']),
            $this->wpPost(['post_status' => 'private']),
            $this->wpPost(['post_type' => 'page']),
            $this->wpPost(['post_type' => 'quelora_product']),
        ];

        foreach ($ids as $id) {
            $this->assertFalse($this->hasRow($id), get_post_status($id) . ' ' . get_post_type($id));
        }
    }

    public function test_trash_untrash_and_permanent_deletion_follow_decision_d9(): void
    {
        $admin = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($admin);
        $id = $this->wpPost();
        $post = $this->interact($id);

        wp_trash_post($id);
        $trashed = $this->posts()->findById($post->id);
        $this->assertNotNull($trashed);
        $this->assertSame(PostRecord::STATUS_TRASH, $trashed->deletionStatus);
        $this->assertSame($admin, $trashed->deletionMovedByWpUserId);
        $this->assertNotNull($trashed->deletionMovedToTrashAt);
        $this->assertNotNull($trashed->deletionScheduledPurgeAt);
        $this->assertSame(
            60 * 86_400_000,
            SqlDateTime::toMilliseconds($trashed->deletionScheduledPurgeAt)
                - SqlDateTime::toMilliseconds($trashed->deletionMovedToTrashAt)
        );
        $this->assertSame($post->title, $trashed->title, 'Saving the trashed post does not touch the content.');
        $this->assertSame($post->link, $trashed->link);

        wp_untrash_post($id);
        $restored = $this->posts()->findById($post->id);
        $this->assertNotNull($restored);
        $this->assertSame(PostRecord::STATUS_ACTIVE, $restored->deletionStatus);
        $this->assertNull($restored->deletionMovedToTrashAt);
        $this->assertNull($restored->deletionMovedByWpUserId);

        wp_trash_post($id);
        wp_delete_post($id, true);
        $deleted = $this->posts()->findById($post->id);
        $this->assertNotNull($deleted, 'The Quelora post is not purged.');
        $this->assertSame(PostRecord::STATUS_TRASH, $deleted->deletionStatus);
        $this->assertSame($trashed->id, $deleted->id);
        $this->assertNull($deleted->wpPostId, 'The link to the deleted post is dropped.');
        $this->assertSame($deleted->entity, EntityId::fromPostId($id));
    }

    public function test_a_post_deleted_without_the_trash_moves_its_quelora_post_to_the_trash(): void
    {
        $id = $this->wpPost();
        $post = $this->interact($id);

        wp_delete_post($id, true);

        $deleted = $this->posts()->findById($post->id);
        $this->assertNotNull($deleted);
        $this->assertSame(PostRecord::STATUS_TRASH, $deleted->deletionStatus);
        $this->assertNull($deleted->deletionMovedByWpUserId, 'No user was logged in.');
        $this->assertNull($deleted->wpPostId);
    }

    public function test_posts_without_a_quelora_post_are_left_alone(): void
    {
        $id = $this->wpPost(['post_status' => 'draft']);

        wp_update_post(['ID' => $id, 'post_title' => 'Edited']);
        wp_trash_post($id);
        wp_untrash_post($id);
        wp_delete_post($id, true);

        $this->assertSame(0, $this->countRows('quelora_posts', 'entity', EntityId::fromPostId($id)));
    }

    public function test_saving_a_published_post_refreshes_its_content_but_not_its_configuration(): void
    {
        $id = $this->wpPost(['post_title' => 'Before', 'post_excerpt' => 'Old.']);
        $post = $this->interact($id);
        $this->setConfig($post->id, '{"limits":{"comment_text":500}}');

        wp_update_post(['ID' => $id, 'post_title' => 'After', 'post_excerpt' => 'New.', 'tags_input' => ['gamma']]);

        $updated = $this->posts()->findById($post->id);
        $this->assertNotNull($updated);
        $this->assertSame('After', $updated->title);
        $this->assertSame('New.', $updated->description);
        $this->assertSame(['gamma'], $updated->metadata['tags'] ?? null, 'Terms saved with the post are seen.');
        $this->assertSame(['limits' => ['comment_text' => 500]], $updated->config);
        $this->assertSame($post->createdAt, $updated->createdAt);
        $this->assertSame($post->reference, $updated->reference);
    }

    public function test_saving_a_post_that_is_not_published_changes_nothing(): void
    {
        $id = $this->wpPost(['post_title' => 'Public']);
        $post = $this->interact($id);

        wp_update_post(['ID' => $id, 'post_title' => 'Hidden', 'post_status' => 'draft']);

        $this->assertEquals($post, $this->posts()->findById($post->id));
    }

    /**
     * The post's first interaction, which creates its Quelora post.
     */
    private function interact(int $wpPostId): PostRecord
    {
        $post = $this->provisioner()->ensureForEntity(EntityId::fromPostId($wpPostId));
        $this->assertNotNull($post);

        return $post;
    }

    private function setConfig(string $id, string $json): void
    {
        $wpdb = $this->db();
        $wpdb->query($wpdb->prepare(
            'UPDATE %i SET config = %s WHERE _id = %s',
            $this->tables->name('quelora_posts'),
            $json,
            $id
        ));
    }
}
