<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Posts;

/**
 * Every case of ThreadContractTest on a site with a persistent object cache (decision D70): the guest bodies come
 * from the cache from the second request on, and the reader's marks must still be their own.
 */
final class ThreadContractPersistentCacheTest extends ThreadContractTest
{
    public function set_up(): void
    {
        parent::set_up();
        $this->usePersistentCache();
    }
}
