<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Moderation;

/**
 * Every case of ModerationEffectsTest on a site with a persistent object cache (decision D70): the moderator's
 * change bumps the post's and the profile's versions, so no reader gets a cached copy from before it.
 */
final class ModerationEffectsPersistentCacheTest extends ModerationEffectsTest
{
    public function set_up(): void
    {
        parent::set_up();
        $this->usePersistentCache();
    }
}
