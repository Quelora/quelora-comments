<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Domain\Posts;

use Quelora\Comments\Domain\Posts\PostResolver;
use Quelora\Comments\Domain\Posts\WordPressPosts;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;

/**
 * Covers the creation of Quelora posts by a write to a post the backfill has not reached yet (decision D73), the
 * lookup by entity and the post types that take comments (decision D40).
 */
final class PostProvisionerTest extends PostTestCase
{
    public function tear_down(): void
    {
        unregister_post_type('quelora_product');
        unregister_post_type('quelora_private');
        $this->remove_added_uploads();
        parent::tear_down();
    }

    public function test_a_write_before_the_backfill_creates_the_post_from_wordpress(): void
    {
        $id = $this->wpPost([
            'post_title' => "\u{00a0}Hello world\u{3000}",
            'post_excerpt' => '<p>The <strong>short</strong> version.</p>',
            'post_content' => 'Body.',
        ]);
        wp_set_post_tags($id, ['alpha', 'beta']);
        wp_set_post_categories($id, [self::factory()->category->create(['name' => 'News'])]);
        $image = self::factory()->attachment->create_upload_object(DIR_TESTDATA . '/images/canola.jpg', $id);
        set_post_thumbnail($id, $image);
        $entity = EntityId::fromPostId($this->withoutRow($id));

        $post = $this->provisioner()->ensureForEntity($entity);

        $this->assertNotNull($post);
        $this->assertSame($entity, $post->entity);
        $this->assertSame($id, $post->wpPostId);
        $this->assertSame('Hello world', $post->title, 'Trimmed like the Mongoose setter, Unicode spaces included.');
        $this->assertSame('The short version.', $post->description);
        $this->assertSame(get_permalink($id), $post->link);
        $this->assertSame(get_permalink($id), $post->reference);
        $this->assertSame('article', $post->type);
        $this->assertSame(get_the_post_thumbnail_url($id, 'full'), $post->image);
        $this->assertNotNull($post->image);
        $this->assertSame(
            ['tags' => ['alpha', 'beta'], 'categories' => ['News'], 'language' => get_locale()],
            $post->metadata
        );
        $this->assertSame([], $post->config, 'Only overrides are stored (decision D71).');
        $this->assertSame('{}', $this->column($post->id, 'config'));
        $this->assertSame(PostRecord::STATUS_ACTIVE, $post->deletionStatus);
        $this->assertSame(0, $post->commentCount);
        $this->assertEquals($post, $this->posts()->findById($post->id), 'The returned row is the stored one.');
    }

    public function test_titles_and_excerpts_are_stored_as_the_text_readers_see(): void
    {
        $id = $this->wpPost([
            'post_title' => "Apple's \"new\" AirPods &amp; more &lt;b&gt;now&lt;/b&gt;",
            'post_excerpt' => 'It\'s here... &copy; 2026',
        ]);

        $post = $this->provisioner()->ensureForEntity(EntityId::fromPostId($this->withoutRow($id)));

        $this->assertNotNull($post);
        $this->assertSame("Apple\u{2019}s \u{201C}new\u{201D} AirPods & more now", $post->title);
        $this->assertSame("It's here... \u{00A9} 2026", $post->description);
    }

    public function test_a_second_interaction_reuses_the_row(): void
    {
        $entity = EntityId::fromPostId($this->withoutRow($this->wpPost()));

        $first = $this->provisioner()->ensureForEntity($entity);
        $this->clock->advance(1000);
        $second = $this->provisioner()->ensureForEntity($entity);

        $this->assertNotNull($first);
        $this->assertEquals($first, $second, 'Found by entity, not written again.');
        $this->assertSame(1, $this->countRows('quelora_posts', 'entity', $entity));
    }

    public function test_lookup_by_entity_reaches_the_quelora_and_the_wordpress_post(): void
    {
        $id = $this->withoutRow($this->wpPost());
        $entity = EntityId::fromPostId($id);
        $resolver = new PostResolver($this->posts(), new WordPressPosts());
        $this->assertNull($resolver->resolve($entity), 'Reads never create: no row, no post.');

        $post = $this->provisioner()->ensureForEntity($entity);
        $resolved = $resolver->resolve($entity);

        $this->assertNotNull($post);
        $this->assertNotNull($resolved);
        $this->assertEquals($post, $resolved->post);
        $this->assertNotNull($resolved->wpPost);
        $this->assertSame($id, $resolved->wpPost->ID);
        $this->assertNull($resolver->resolve(EntityId::fromNodeId('post-999999')));
    }

    public function test_an_imported_post_is_resolved_by_entity_and_linked_on_save(): void
    {
        $id = $this->withoutRow($this->wpPost(['post_title' => 'Local title']));
        $imported = new PostRecord(
            id: $this->ids->generate(),
            entity: EntityId::fromPostId($id),
            config: ['limits' => ['comment_text' => 500]],
            createdAt: $this->now(),
            updatedAt: $this->now(),
            title: 'Cloud title',
            metadata: ['custom' => 'kept']
        );
        $this->posts()->insert($imported);
        $wpPost = get_post($id);
        $this->assertNotNull($wpPost);

        $post = $this->provisioner()->ensureForWpPost($wpPost);

        $this->assertNotNull($post);
        $this->assertSame($imported->id, $post->id);
        $this->assertSame($id, $post->wpPostId);
        $this->assertSame('Local title', $post->title);
        $this->assertSame(['limits' => ['comment_text' => 500]], $post->config, 'The configuration is untouched.');
        $this->assertSame('kept', $post->metadata['custom'] ?? null, 'Only the synced metadata paths change.');
        $this->assertNull($post->reference, '`reference` is set on insert only.');
    }

    public function test_unknown_entities_and_posts_that_do_not_qualify_create_nothing(): void
    {
        $draft = $this->wpPost(['post_status' => 'draft']);
        $private = $this->wpPost(['post_status' => 'private']);
        $attachment = self::factory()->attachment->create_object(['file' => 'a.jpg', 'post_status' => 'publish']);

        foreach (['post-999999', "post-{$draft}", "post-{$private}", "post-{$attachment}"] as $nodeId) {
            $this->assertNull($this->provisioner()->ensureForEntity(EntityId::fromNodeId($nodeId)), $nodeId);
        }
        $this->assertSame(0, (int) $this->db()->get_var(
            $this->db()->prepare('SELECT COUNT(*) FROM %i', $this->tables->name('quelora_posts'))
        ));
    }

    public function test_pages_qualify_by_default_and_custom_types_once_enabled(): void
    {
        register_post_type('quelora_product', ['public' => true]);
        register_post_type('quelora_private', ['public' => false]);
        $page = EntityId::fromPostId($this->wpPost(['post_type' => 'page']));
        $product = EntityId::fromPostId($this->wpPost(['post_type' => 'quelora_product']));
        $hidden = EntityId::fromPostId($this->wpPost(['post_type' => 'quelora_private']));

        $this->assertNotNull($this->provisioner()->ensureForEntity($page));
        $this->assertNull($this->provisioner()->ensureForEntity($product), 'Custom types are off by default.');
        $this->assertSame(0, $this->countRows('quelora_posts', 'entity', $product), 'Publishing created none.');

        update_option(OptionNames::POST_TYPES, ['post', 'quelora_product', 'quelora_private']);
        $this->assertNotNull($this->provisioner()->ensureForEntity($product));
        $this->assertNull($this->provisioner()->ensureForEntity($hidden), 'A type that is not public never qualifies.');

        update_option(OptionNames::POST_TYPES, ['post']);
        $other = EntityId::fromPostId($this->wpPost(['post_type' => 'page']));
        $this->assertNull($this->provisioner()->ensureForEntity($other), 'Pages can be disabled.');
        $this->assertNotNull(
            $this->provisioner()->ensureForEntity($page),
            'A post that already has its Quelora post keeps it.'
        );
    }

    public function test_a_lost_race_returns_the_row_the_other_request_created(): void
    {
        $id = $this->withoutRow($this->wpPost());
        $entity = EntityId::fromPostId($id);
        $winner = null;
        // Reading the title runs between the lookup and the insert: the other request inserts there.
        $interleave = function (string $title) use ($entity, &$winner): string {
            if (null === $winner) {
                $winner = new PostRecord(
                    id: $this->ids->generate(),
                    entity: $entity,
                    config: [],
                    createdAt: $this->now(),
                    updatedAt: $this->now()
                );
                $this->posts()->insert($winner);
            }

            return $title;
        };
        add_filter('the_title', $interleave);

        try {
            $post = $this->provisioner()->ensureForEntity($entity);
        } finally {
            remove_filter('the_title', $interleave);
        }

        $this->assertNotNull($winner);
        $this->assertNotNull($post);
        $this->assertSame($winner->id, $post->id);
        $this->assertSame(1, $this->countRows('quelora_posts', 'entity', $entity));
    }

    private function column(string $id, string $column): ?string
    {
        $wpdb = $this->db();
        $value = $wpdb->get_var($wpdb->prepare(
            'SELECT %i FROM %i WHERE _id = %s',
            $column,
            $this->tables->name('quelora_posts'),
            $id
        ));

        return null === $value ? null : (string) $value;
    }
}
