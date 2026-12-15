<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Profiles;

/**
 * Every case of ProfileWritesContractTest with WordPress's object cache acting as a persistent drop-in (decision D70,
 * docs/performance.md): the same invalidation through `wp_cache_*` as through the in-memory double of
 * ProfileWritesContractPersistentCacheTest.
 */
final class ProfileWritesContractDropInCacheTest extends ProfileWritesContractTest
{
    public function set_up(): void
    {
        parent::set_up();
        $this->useDropInCache();
    }
}
