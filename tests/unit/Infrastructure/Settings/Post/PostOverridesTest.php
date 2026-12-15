<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Settings\Post;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Settings\Post\EffectivePostConfig;
use Quelora\Comments\Infrastructure\Settings\Post\PostOverrides;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;

/**
 * Covers decision D71: a post stores only what differs from the site's effective post configuration.
 */
final class PostOverridesTest extends TestCase
{
    public function testSavingTheSitesValuesStoresNothing(): void
    {
        $site = SitePostConfigStore::DEFAULTS;
        $form = EffectivePostConfig::resolve($site, []);

        self::assertSame([], PostOverrides::afterSave($site, [], $form));
    }

    public function testOnlyTheChangedPathsAreStored(): void
    {
        $site = SitePostConfigStore::DEFAULTS;
        $form = EffectivePostConfig::resolve($site, []);
        $form['interaction']['allow_shares'] = false;
        $form['limits']['comment_text'] = 500;
        $form['tags'] = ['news'];

        self::assertSame(
            [
                'interaction' => ['allow_shares' => false],
                'limits' => ['comment_text' => 500],
                'tags' => ['news'],
            ],
            PostOverrides::afterSave($site, [], $form)
        );
    }

    public function testAFieldTheRequestLeavesOutKeepsItsOverride(): void
    {
        $stored = ['limits' => ['reply_text' => 120]];

        $overrides = PostOverrides::afterSave(
            SitePostConfigStore::DEFAULTS,
            $stored,
            ['interaction' => ['allow_likes' => false]]
        );

        self::assertSame(
            ['interaction' => ['allow_likes' => false], 'limits' => ['reply_text' => 120]],
            $overrides
        );
    }

    public function testAFieldTheRequestLeavesOutKeepsFollowingTheSite(): void
    {
        // The Post.config default of enable_content_moderation is true, the site's false: an omitted field must not
        // become a copy of the Post.config default.
        $overrides = PostOverrides::afterSave(SitePostConfigStore::DEFAULTS, [], ['visibility' => 'public']);

        self::assertSame([], $overrides);
    }

    public function testSettingAFieldBackToTheSitesValueDropsTheOverride(): void
    {
        $overrides = PostOverrides::afterSave(
            SitePostConfigStore::DEFAULTS,
            ['limits' => ['comment_text' => 500]],
            ['limits' => ['comment_text' => 200]]
        );

        self::assertSame([], $overrides);
    }

    public function testInvalidValuesAreRepairedBeforeTheyAreCompared(): void
    {
        $overrides = PostOverrides::afterSave(
            SitePostConfigStore::DEFAULTS,
            [],
            ['visibility' => 'everyone', 'limits' => ['comment_text' => -1], 'unknown' => true]
        );

        self::assertSame([], $overrides, 'Invalid values fall back to defaults, unknown keys are dropped.');
    }

    public function testListsCompareAsAWhole(): void
    {
        $site = ['moderation' => ['banned_words' => ['one', 'two']]];

        self::assertSame(
            [],
            PostOverrides::afterSave($site, [], ['moderation' => ['banned_words' => ['one', 'two']]])
        );
        self::assertSame(
            ['moderation' => ['banned_words' => ['one']]],
            PostOverrides::afterSave($site, [], ['moderation' => ['banned_words' => ['one']]])
        );
    }

    public function testNumbersCompareByValue(): void
    {
        self::assertSame([], PostOverrides::between(['limits' => ['comment_text' => 200.0]], [
            'limits' => ['comment_text' => 200],
        ]));
    }
}
