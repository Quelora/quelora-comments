<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Posts;

/**
 * Every case of ThreadPaginationTest on a site with a persistent object cache (decision D70).
 */
final class ThreadPaginationPersistentCacheTest extends ThreadPaginationTest
{
    public function set_up(): void
    {
        parent::set_up();
        $this->usePersistentCache();
    }
}
