<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Performance;

use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Cache\WordPressObjectCache;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Tests\Integration\Frontend\FrontendTestCase;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryPersistentCache;

/**
 * The query budget of a post's page (docs/performance.md): the statements the plugin runs on its own tables while
 * WordPress renders the post, its comments area and its footer, that is the anchor with the server-rendered list of
 * the latest comments (stage 4.7), the inline config and the loader. The same on a post with two comments and on one
 * with many more authors, and within the budget; with a persistent object cache the list comes from the cached guest
 * thread (decision D70).
 */
final class PageQueryBudgetTest extends FrontendTestCase
{
    /** Without a persistent object cache: the post, its first thread page and the authors of that page. */
    private const BUDGET = 3;

    /** With one, once the thread page is cached: the post. */
    private const BUDGET_PERSISTENT = 1;

    private int $made = 0;

    public function test_without_a_persistent_object_cache(): void
    {
        $this->assertBudget(self::BUDGET);
    }

    public function test_with_a_persistent_object_cache(): void
    {
        $this->pageCache = new CacheService(new InMemoryPersistentCache($this->clock));
        $this->assertBudget(self::BUDGET_PERSISTENT);
    }

    public function test_with_wordpress_object_cache_as_a_drop_in(): void
    {
        $previous = (bool) wp_using_ext_object_cache(true);
        try {
            $this->pageCache = new CacheService(new WordPressObjectCache());
            $this->assertBudget(self::BUDGET_PERSISTENT);
        } finally {
            wp_using_ext_object_cache($previous);
        }
    }

    private function assertBudget(int $budget): void
    {
        $postId = $this->publishedPost();
        $post = $this->posts()->findByEntity(EntityId::fromPostId($postId));
        $this->assertNotNull($post);
        $this->addComments($post, 2);
        $small = $this->statements($postId);
        $this->addComments($post, 20);
        $large = $this->statements($postId);

        $this->assertSame($small, $large, 'The page view grows with the comments.');
        $this->assertLessThanOrEqual($budget, $large, 'The page view is over its budget.');
    }

    /**
     * Comments by as many new authors, each with a reply by the author before.
     */
    private function addComments(PostRecord $post, int $authors): void
    {
        $previous = $this->makeProfile('pagebudget' . $this->made++);
        for ($i = 0; $i < $authors; ++$i) {
            $author = $this->makeProfile('pagebudget' . $this->made++);
            $comment = $this->makeComment($post, $author);
            $this->makeComment($post, $previous, $comment);
            $previous = $author;
        }
        // Written around the comment routes, which bump the post's version on every write.
        if (null !== $this->pageCache) {
            $this->pageCache->bump(CacheService::post($post->id));
        }
    }

    /**
     * Statements on the plugin's tables while the page renders; with a cache, on the second view.
     */
    private function statements(int $postId): int
    {
        if (null !== $this->pageCache) {
            $this->render($postId);
        }
        $tables = $this->db()->prefix . 'quelora_';
        $count = 0;
        $spy = static function (string $query) use ($tables, &$count): string {
            if (str_contains($query, $tables)) {
                ++$count;
            }

            return $query;
        };
        add_filter('query', $spy);
        try {
            $html = $this->render($postId);
        } finally {
            remove_filter('query', $spy);
        }
        $this->assertStringContainsString('quelora-recent-comments', $html, 'The page shows the latest comments.');

        return $count;
    }
}
