<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

/**
 * Every case of CommentReportsContractTest with WordPress's object cache acting as a persistent drop-in (decision D70,
 * docs/performance.md): the same invalidation through `wp_cache_*` as through the in-memory double of
 * CommentReportsContractPersistentCacheTest.
 */
final class CommentReportsContractDropInCacheTest extends CommentReportsContractTest
{
    public function set_up(): void
    {
        parent::set_up();
        $this->useDropInCache();
    }
}
