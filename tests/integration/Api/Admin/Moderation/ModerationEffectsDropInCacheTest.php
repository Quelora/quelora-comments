<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Moderation;

/**
 * Every case of ModerationEffectsTest with WordPress's object cache acting as a persistent drop-in (decision D70,
 * docs/performance.md): the same invalidation through `wp_cache_*` as through the in-memory double of
 * ModerationEffectsPersistentCacheTest.
 */
final class ModerationEffectsDropInCacheTest extends ModerationEffectsTest
{
    public function set_up(): void
    {
        parent::set_up();
        $this->useDropInCache();
    }
}
