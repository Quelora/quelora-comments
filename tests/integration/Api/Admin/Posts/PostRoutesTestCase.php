<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Posts;

use Quelora\Comments\Api\Admin\Settings\JsonObjects;
use Quelora\Comments\Infrastructure\Database\Repository\Counters;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\SystemClock;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Settings\Post\EffectivePostConfig;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Contract\Harness\Normalizer;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;
use stdClass;

/**
 * The posts routes (specs/admin-api.md P1–P5) on the plugin the test suite loaded, with the posts table at hand.
 */
abstract class PostRoutesTestCase extends AdminRoutesTestCase
{
    /** Ids handed out by idAt(), so ids of the same second still follow the order of creation. */
    private static int $sequence = 0;

    /**
     * An ObjectId of this creation time (milliseconds), larger than every id handed out before for the same second,
     * as the ids of posts created one after the other are.
     */
    protected static function idAt(int $milliseconds): string
    {
        return sprintf('%08x', intdiv($milliseconds, 1000)) . '0000000000' . sprintf('%06x', ++self::$sequence);
    }

    /**
     * The Quelora posts.
     */
    protected function posts(): PostRepository
    {
        global $wpdb;
        $tables = new TableRegistry($wpdb->prefix);

        return new PostRepository($wpdb, $tables, new Counters($wpdb, $tables), new SystemClock());
    }

    /**
     * A published post by this author, and its entity (its Quelora post is created on publish, decision D73).
     *
     * @return array{0: int, 1: string}
     */
    protected function publishedPost(int $author): array
    {
        $id = self::factory()->post->create([
            'post_status' => 'publish',
            'post_author' => $author,
            'post_title' => 'A post with comments',
        ]);

        return [$id, EntityId::fromPostId($id)];
    }

    /**
     * The effective configuration of a post with these overrides on a site without saved defaults (decision D71),
     * as the normalizer writes it.
     *
     * @param array<mixed> $overrides
     */
    protected static function expectedConfig(array $overrides = []): stdClass
    {
        $site = (new SitePostConfigStore(new WordPressOptionStore()))->current();
        $config = json_decode((string) wp_json_encode(
            JsonObjects::of(EffectivePostConfig::resolve($site, $overrides))
        ));
        $normalized = (new Normalizer())->normalize($config);
        if (!$normalized instanceof stdClass) {
            self::fail('The configuration is an object.');
        }

        return $normalized;
    }
}
