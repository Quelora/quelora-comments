<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Domain\Posts;

use Quelora\Comments\Domain\Posts\PostTargets;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;

/**
 * The public API reads and writes only the Quelora posts of published WordPress posts without a password: entities
 * are derived from post ids, so a draft's or a private post's settings, title and comments must not be reachable by
 * guessing one (PostVisibility).
 */
final class PostVisibilityTest extends PostTestCase
{
    public function test_a_published_post_is_public(): void
    {
        $entity = EntityId::fromPostId($this->wpPost());

        $this->assertPublic($entity, true);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function hidden(): iterable
    {
        yield 'back to draft' => [['post_status' => 'draft']];
        yield 'private' => [['post_status' => 'private']];
        yield 'pending' => [['post_status' => 'pending']];
        yield 'password protected' => [['post_password' => 'secret']];
    }

    /**
     * @dataProvider hidden
     * @param array<string, mixed> $change
     */
    public function test_a_post_that_stops_being_public_leaves_the_public_api(array $change): void
    {
        $id = $this->wpPost();
        $entity = EntityId::fromPostId($id);
        $this->assertNotNull($this->posts()->findByEntity($entity), 'Publishing created the Quelora post.');

        wp_update_post(array_merge(['ID' => $id], $change));
        clean_post_cache($id);

        $this->assertPublic($entity, false);
        $this->assertNotNull($this->posts()->findByEntity($entity), 'The Quelora post is kept, with its comments.');
    }

    public function test_a_drafts_post_from_the_editor_becomes_public_when_published(): void
    {
        $id = $this->wpPost(['post_status' => 'draft']);
        $entity = EntityId::fromPostId($id);
        $this->assertNotNull($this->provisioner()->ensureForEditing($entity), 'The editor saved its settings.');

        $this->assertPublic($entity, false);

        wp_publish_post($id);
        clean_post_cache($id);

        $this->assertPublic($entity, true);
    }

    private function assertPublic(string $entity, bool $public): void
    {
        $stored = $this->posts()->findByEntity($entity);
        $targets = new PostTargets($this->provisioner(), new SitePostConfigStore(new WordPressOptionStore()));

        $this->assertSame($public, null !== $this->posts()->findActiveByEntity($entity), 'findActiveByEntity');
        $this->assertSame($public, [] !== $this->posts()->findActiveByEntities([$entity]), 'findActiveByEntities');
        $this->assertSame(
            $public,
            null !== $stored && [] !== $this->posts()->findActiveByIds([$stored->id]),
            'findActiveByIds'
        );
        $this->assertSame($public, null !== $targets->forWrite($entity), 'forWrite');
    }
}
