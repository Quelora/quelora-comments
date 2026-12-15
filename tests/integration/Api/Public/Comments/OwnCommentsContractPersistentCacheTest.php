<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

/**
 * Every case of OwnCommentsContractTest on a site with a persistent object cache (decision D70).
 */
final class OwnCommentsContractPersistentCacheTest extends OwnCommentsContractTest
{
    public function set_up(): void
    {
        parent::set_up();
        $this->usePersistentCache();
    }
}
