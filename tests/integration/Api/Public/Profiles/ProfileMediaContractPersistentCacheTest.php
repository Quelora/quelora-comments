<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Profiles;

/**
 * Every case of ProfileMediaContractTest on a site with a persistent object cache (decision D70).
 */
final class ProfileMediaContractPersistentCacheTest extends ProfileMediaContractTest
{
    public function set_up(): void
    {
        parent::set_up();
        $this->usePersistentCache();
    }
}
