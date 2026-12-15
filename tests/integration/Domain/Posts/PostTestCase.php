<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Domain\Posts;

use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Domain\Posts\EntityLookup;
use Quelora\Comments\Domain\Posts\PostProvisioner;
use Quelora\Comments\Domain\Posts\WordPressPosts;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository\RepositoryTestCase;

/**
 * Builds the posts domain against the real tables, and WordPress posts to interact with.
 */
abstract class PostTestCase extends RepositoryTestCase
{
    protected function provisioner(): PostProvisioner
    {
        return new PostProvisioner(
            $this->posts(),
            new WordPressPosts(),
            new EntityLookup($this->db()),
            new EnabledPostTypes(
                new WordPressOptionStore(),
                static function (string $type): bool {
                    $object = get_post_type_object($type);

                    return null !== $object && $object->public;
                }
            ),
            $this->ids,
            $this->clock
        );
    }

    /**
     * A WordPress post; published unless the arguments say otherwise.
     *
     * @param array<string, mixed> $args wp_insert_post() arguments.
     */
    protected function wpPost(array $args = []): int
    {
        return self::factory()->post->create(array_merge(['post_status' => 'publish'], $args));
    }

    /**
     * Removes the Quelora post that publishing created, as for a post published before the plugin ran.
     */
    protected function withoutRow(int $wpPostId): int
    {
        $this->db()->delete($this->tables->name('quelora_posts'), ['entity' => EntityId::fromPostId($wpPostId)]);

        return $wpPostId;
    }

    /**
     * Whether a Quelora post exists for the WordPress post.
     */
    protected function hasRow(int $wpPostId): bool
    {
        return 1 === $this->countRows('quelora_posts', 'entity', EntityId::fromPostId($wpPostId));
    }
}
