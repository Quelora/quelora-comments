<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Posts;

/**
 * Every case of ReactionsContractTest on a site with a persistent object cache (decision D70): a cached thread or
 * likers list must not outlive the like or share that changed it.
 */
final class ReactionsContractPersistentCacheTest extends ReactionsContractTest
{
    public function set_up(): void
    {
        parent::set_up();
        $this->usePersistentCache();
    }
}
