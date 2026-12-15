<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Posts;

use Quelora\Comments\Infrastructure\Id\EntityId;
use WP_REST_Response;

/**
 * Comment settings saved from the post editor before the post is published (specs/admin-ui-porting.md §4.7, T20):
 * P3 creates the draft's Quelora post, linked to it, and publishing it later (decision D73, PostSync) completes that
 * post instead of creating another, so the settings saved on the draft stay.
 */
final class PostFormDraftTest extends PostRoutesTestCase
{
    public function test_settings_saved_on_a_draft_survive_its_publication(): void
    {
        $author = $this->logIn('author');
        $id = self::factory()->post->create([
            'post_status' => 'draft',
            'post_author' => $author,
            'post_title' => 'A draft with comment settings',
        ]);
        $entity = EntityId::fromPostId($id);

        $saved = $this->save($entity, ['limits' => ['comment_text' => 500], 'comment_status' => 'closed']);

        $this->assertSame(200, $saved->get_status());
        $draft = $this->posts()->findByEntity($entity);
        $this->assertNotNull($draft);
        $this->assertSame($id, $draft->wpPostId, 'The draft\'s Quelora post is linked to it.');
        $this->assertSame('A draft with comment settings', $draft->title);
        $this->assertNull($draft->link, 'A draft has no address yet.');
        $this->assertSame(get_permalink($id), $draft->reference, 'Set on insert: the draft\'s `?p=` address.');
        $this->assertSame(500, $draft->config['limits']['comment_text'] ?? null);
        $this->assertSame('closed', $draft->config['comment_status'] ?? null);
        $draftReference = $draft->reference;

        // A pretty permalink, so the published address differs from the draft's.
        $this->set_permalink_structure('/%postname%/');
        wp_update_post(['ID' => $id, 'post_status' => 'publish', 'post_title' => 'The published title']);

        $published = $this->posts()->findByEntity($entity);
        $this->assertNotNull($published);
        $this->assertSame($draft->id, $published->id, 'Publishing reuses the draft\'s Quelora post.');
        $this->assertSame($id, $published->wpPostId);
        $this->assertSame('The published title', $published->title);
        $this->assertSame(get_permalink($id), $published->link);
        $this->assertNotSame($draftReference, $published->link);
        $this->assertSame($draftReference, $published->reference, 'Set on insert only, as the sync does.');
        $this->assertSame($draft->config, $published->config, 'The settings saved on the draft stay.');
        $this->assertSame(1, $this->rowsOf($id));
        $config = $this->load($entity)['config'];
        $this->assertSame(500, $config['limits']['comment_text']);
        $this->assertSame('closed', $config['comment_status']);
    }

    public function test_a_new_post_saved_before_its_first_draft_save_keeps_its_settings(): void
    {
        $author = $this->logIn('author');
        // What the block editor creates when "Add New" opens: an auto-draft with no title.
        $id = self::factory()->post->create([
            'post_status' => 'auto-draft',
            'post_author' => $author,
            'post_title' => '',
        ]);
        $entity = EntityId::fromPostId($id);

        $this->assertSame(200, $this->save($entity, ['interaction' => ['allow_likes' => false]])->get_status());
        $draft = $this->posts()->findByEntity($entity);
        $this->assertNotNull($draft);
        $this->assertSame($id, $draft->wpPostId);

        wp_update_post(['ID' => $id, 'post_status' => 'publish', 'post_title' => 'Written later']);

        $published = $this->posts()->findByEntity($entity);
        $this->assertNotNull($published);
        $this->assertSame($draft->id, $published->id);
        $this->assertSame('Written later', $published->title);
        $this->assertSame(['interaction' => ['allow_likes' => false]], $published->config);
        $this->assertSame(1, $this->rowsOf($id));
    }

    public function test_a_draft_of_a_type_without_comments_gets_no_quelora_post_linked(): void
    {
        $this->logIn('administrator');
        register_post_type('quelora_e2e_note', ['public' => true]);
        $id = self::factory()->post->create(['post_status' => 'draft', 'post_type' => 'quelora_e2e_note']);
        $entity = EntityId::fromPostId($id);

        $this->save($entity, ['comment_status' => 'closed']);

        $post = $this->posts()->findByEntity($entity);
        $this->assertTrue(null === $post || null === $post->wpPostId);
        unregister_post_type('quelora_e2e_note');
    }

    /**
     * Sends P3 for the entity with this configuration, as the editor's dialog does (no post fields).
     *
     * @param array<string, mixed> $config
     */
    private function save(string $entity, array $config): WP_REST_Response
    {
        return $this->call('PUT', '/client/upsert-post', ['cid' => 'local', 'entity' => $entity, 'config' => $config]);
    }

    /**
     * P2's `data` for the entity.
     *
     * @return array<string, mixed>
     */
    private function load(string $entity): array
    {
        $response = $this->call('GET', '/client/post/local/' . $entity . '/');
        $this->assertSame(200, $response->get_status());

        return $this->body($response)['data'];
    }

    /**
     * Quelora posts linked to this WordPress post or of its entity.
     */
    private function rowsOf(int $wpPostId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE wp_post_id = %d OR entity = %s',
            $wpdb->prefix . 'quelora_posts',
            $wpPostId,
            EntityId::fromPostId($wpPostId)
        ));
    }
}
