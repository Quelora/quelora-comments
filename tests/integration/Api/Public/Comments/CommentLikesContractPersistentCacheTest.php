<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

/**
 * Every case of CommentLikesContractTest on a site with a persistent object cache (decision D70).
 */
final class CommentLikesContractPersistentCacheTest extends CommentLikesContractTest
{
    public function set_up(): void
    {
        parent::set_up();
        $this->usePersistentCache();
    }
}
