<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Settings\Post;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Settings\Post\PostConfig;

/**
 * Covers `PostConfig::validate` as specs/data-model.md §10.3 specifies it.
 */
final class PostConfigTest extends TestCase
{
    public function testDefaultsAreThePostDefaultsWithEmptyTags(): void
    {
        $defaults = PostConfig::validate(null);

        self::assertSame([], $defaults['tags'], 'D16: no demo tags.');
        self::assertSame('public', $defaults['visibility']);
        self::assertTrue($defaults['moderation']['enable_content_moderation']);
        self::assertSame(200, $defaults['limits']['comment_text']);
        self::assertSame(5, $defaults['editing']['edit_time_limit']);
        self::assertNull($defaults['liveMode']['startTime']);
        self::assertSame(
            [
                'visibility', 'comment_status', 'interaction', 'moderation', 'limits', 'tags', 'category',
                'publish_schedule', 'notifications', 'editing', 'language', 'expiration', 'audio', 'liveMode',
                'comments',
            ],
            array_keys($defaults)
        );
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function noConfig(): iterable
    {
        yield 'null' => [null];
        yield 'false' => [false];
        yield 'empty string' => [''];
        yield 'zero' => [0];
        yield 'a string' => ['config'];
        yield 'empty object' => [[]];
    }

    /**
     * @dataProvider noConfig
     */
    public function testGivesTheDefaultsWithoutAConfig(mixed $config): void
    {
        self::assertSame(PostConfig::DEFAULTS, PostConfig::validate($config));
    }

    public function testKeepsValidValuesInDeclarationOrderAndDropsUnknownKeys(): void
    {
        $out = PostConfig::validate([
            'location' => ['enable' => true],
            'comments' => ['allowGif' => true, 'extra' => 1],
            'visibility' => 'private',
            'interaction' => ['allow_likes' => false, 'allow_view_comments' => false],
        ]);

        self::assertSame(array_keys(PostConfig::DEFAULTS), array_keys($out));
        self::assertSame('private', $out['visibility']);
        self::assertSame(['allowGif' => true], $out['comments']);
        self::assertFalse($out['interaction']['allow_likes']);
        self::assertTrue($out['interaction']['allow_comments']);
        self::assertArrayNotHasKey('allow_view_comments', $out['interaction']);
    }

    /**
     * Invalid values fall back to the default of the key or sub-key.
     *
     * @return iterable<string, array{array<string, mixed>, list<string>, mixed}>
     */
    public static function invalidValues(): iterable
    {
        yield 'visibility outside the enum' => [['visibility' => 'secret'], ['visibility'], 'public'];
        yield 'comment_status not a string' => [['comment_status' => true], ['comment_status'], 'open'];
        yield 'category of 51 characters' => [['category' => str_repeat('c', 51)], ['category'], 'General'];
        yield 'tags not a list' => [['tags' => 'a,b'], ['tags'], []];
        yield 'tags as an object' => [['tags' => ['a' => 'x']], ['tags'], []];
        yield 'boolean given as 1' => [['interaction' => ['allow_likes' => 1]], ['interaction', 'allow_likes'], true];
        yield 'block not an object' => [['editing' => 'yes'], ['editing'], PostConfig::DEFAULTS['editing']];
        yield 'block given as null' => [['audio' => null], ['audio'], PostConfig::DEFAULTS['audio']];
        yield 'prompt of 201 units' => [
            ['moderation' => ['moderation_prompt' => str_repeat('🔑', 100) . 'x']],
            ['moderation', 'moderation_prompt'],
            '',
        ];
        yield 'banned words not a list' => [
            ['moderation' => ['banned_words' => 'spam']],
            ['moderation', 'banned_words'],
            [],
        ];
        yield 'limit of zero' => [['limits' => ['comment_text' => 0]], ['limits', 'comment_text'], 200];
        yield 'limit as a string' => [['limits' => ['reply_text' => '300']], ['limits', 'reply_text'], 200];
        yield 'negative edit time' => [['editing' => ['edit_time_limit' => -1]], ['editing', 'edit_time_limit'], 5];
        yield 'bitrate of zero' => [['audio' => ['bitrate' => 0]], ['audio', 'bitrate'], 16000];
        yield 'unparseable schedule' => [
            ['publish_schedule' => ['scheduled_time' => 'tomorrow']],
            ['publish_schedule', 'scheduled_time'],
            '2100-12-31T23:59:59Z',
        ];
        yield 'expire_at not a string' => [
            ['expiration' => ['expire_at' => 1700000000]],
            ['expiration', 'expire_at'],
            '2100-12-31T23:59:59Z',
        ];
        yield 'language code of 11' => [
            ['language' => ['post_language' => str_repeat('e', 11)]],
            ['language', 'post_language'],
            'en',
        ];
        yield 'live start not a date' => [['liveMode' => ['startTime' => 'now']], ['liveMode', 'startTime'], null];
        yield 'max clients not a number' => [['liveMode' => ['maxClients' => '9']], ['liveMode', 'maxClients'], 300];
    }

    /**
     * @dataProvider invalidValues
     *
     * @param array<string, mixed> $config
     * @param list<string>         $path
     */
    public function testReplacesInvalidValuesWithTheirDefault(array $config, array $path, mixed $expected): void
    {
        $out = PostConfig::validate($config);
        foreach ($path as $segment) {
            $out = $out[$segment];
        }

        self::assertSame($expected, $out);
    }

    public function testAcceptsEdgeValuesTheOriginalAccepts(): void
    {
        $out = PostConfig::validate([
            'category' => str_repeat('c', 50),
            'editing' => ['edit_time_limit' => 0],
            'audio' => ['max_recording_seconds' => 0, 'bitrate' => 0.5],
            'limits' => ['post_text' => 1.5],
            'liveMode' => ['maxClients' => -3, 'startTime' => '2030-01-01T10:00:00Z', 'isLiveActive' => true],
            'publish_schedule' => ['immediate' => false, 'scheduled_time' => 'Tue, 1 Jul 2003 10:52:37 +0200'],
        ]);

        self::assertSame(str_repeat('c', 50), $out['category']);
        self::assertSame(0, $out['editing']['edit_time_limit']);
        self::assertSame(0, $out['audio']['max_recording_seconds']);
        self::assertSame(0.5, $out['audio']['bitrate']);
        self::assertSame(1.5, $out['limits']['post_text']);
        $live = ['isLiveActive' => true, 'startTime' => '2030-01-01T10:00:00Z', 'maxClients' => -3];
        self::assertSame($live, $out['liveMode']);
        self::assertSame('Tue, 1 Jul 2003 10:52:37 +0200', $out['publish_schedule']['scheduled_time']);
    }

    public function testFiltersBannedWordsAndTags(): void
    {
        $tags = ['a', 7, str_repeat('t', 31), 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j', 'k'];
        $out = PostConfig::validate([
            'tags' => $tags,
            'moderation' => ['banned_words' => ['spam', null, str_repeat('w', 51), 'scam']],
        ]);

        self::assertSame(['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j'], $out['tags']);
        self::assertSame(['spam', 'scam'], $out['moderation']['banned_words']);
    }

    public function testAListGivenForAnObjectYieldsItsDefaults(): void
    {
        $out = PostConfig::validate(['interaction' => [false]]);

        self::assertSame(PostConfig::DEFAULTS['interaction'], $out['interaction']);
    }
}
