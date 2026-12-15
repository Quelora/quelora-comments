<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Settings\Post;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Settings\Post\EffectivePostConfig;
use Quelora\Comments\Infrastructure\Settings\Post\PostConfig;

/**
 * Covers decision D19: post over site over defaults, field by field.
 */
final class EffectivePostConfigTest extends TestCase
{
    public function testWithoutSiteOrPostValuesTheDefaultsApply(): void
    {
        self::assertSame(PostConfig::DEFAULTS, EffectivePostConfig::resolve([], null));
    }

    public function testTheSiteOverridesTheDefaults(): void
    {
        $config = EffectivePostConfig::resolve(['limits' => ['comment_text' => 500]], []);

        self::assertSame(500, $config['limits']['comment_text']);
        self::assertSame(1000, $config['limits']['post_text']);
    }

    public function testThePostOverridesTheSiteFieldByField(): void
    {
        $site = [
            'limits' => ['comment_text' => 500, 'reply_text' => 400],
            'moderation' => ['enable_content_moderation' => false, 'banned_words' => ['site']],
            'visibility' => 'public',
        ];
        $post = [
            'limits' => ['reply_text' => 100],
            'moderation' => ['banned_words' => ['post']],
        ];

        $config = EffectivePostConfig::resolve($site, $post);

        // The post's limits block does not hide the site's other limits (the original replaced whole blocks).
        self::assertSame(['post_text' => 1000, 'comment_text' => 500, 'reply_text' => 100], $config['limits']);
        self::assertFalse($config['moderation']['enable_content_moderation']);
        self::assertSame(['post'], $config['moderation']['banned_words'], 'Lists replace, they do not merge.');
        self::assertSame('public', $config['visibility']);
    }

    public function testThePostCanTurnOffWhatTheSiteTurnsOn(): void
    {
        $config = EffectivePostConfig::resolve(
            ['comments' => ['allowGif' => true]],
            ['comments' => ['allowGif' => false]]
        );

        self::assertFalse($config['comments']['allowGif']);
    }

    public function testTheResultIsSanitized(): void
    {
        $config = EffectivePostConfig::resolve(['unknown' => 1], ['visibility' => 'secret', 'tags' => ['a']]);

        self::assertArrayNotHasKey('unknown', $config);
        self::assertSame('public', $config['visibility']);
        self::assertSame(['a'], $config['tags']);
    }

    public function testANonObjectPostConfigOverridesNothing(): void
    {
        self::assertSame(
            EffectivePostConfig::resolve(['visibility' => 'private'], []),
            EffectivePostConfig::resolve(['visibility' => 'private'], 'broken')
        );
    }
}
