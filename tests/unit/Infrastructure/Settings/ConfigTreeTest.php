<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Settings;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Settings\ConfigTree;

/**
 * Covers the deep merge of `deepMerge.js` and the path helpers.
 */
final class ConfigTreeTest extends TestCase
{
    public function testMergesObjectsKeyByKey(): void
    {
        $merged = ConfigTree::merge(
            ['limits' => ['comment_text' => 200, 'reply_text' => 200], 'category' => 'General'],
            ['limits' => ['comment_text' => 500]]
        );

        self::assertSame(['limits' => ['comment_text' => 500, 'reply_text' => 200], 'category' => 'General'], $merged);
    }

    public function testListsAndScalarsReplace(): void
    {
        $merged = ConfigTree::merge(
            ['moderation' => ['banned_words' => ['a', 'b', 'c']], 'visibility' => 'public'],
            ['moderation' => ['banned_words' => ['x']], 'visibility' => 'private']
        );

        self::assertSame(['moderation' => ['banned_words' => ['x']], 'visibility' => 'private'], $merged);
    }

    public function testAnEmptyArrayOverAnObjectIsAnEmptyObject(): void
    {
        $target = ['interaction' => ['allow_likes' => true]];

        self::assertSame($target, ConfigTree::merge($target, ['interaction' => []]));
    }

    public function testAnEmptyArrayOverAListIsAnEmptyList(): void
    {
        self::assertSame(['tags' => []], ConfigTree::merge(['tags' => ['a']], ['tags' => []]));
    }

    public function testAnObjectOverAScalarCreatesTheObject(): void
    {
        self::assertSame(['a' => ['b' => 1]], ConfigTree::merge(['a' => 'text'], ['a' => ['b' => 1]]));
    }

    public function testNullReplaces(): void
    {
        self::assertSame(['a' => null], ConfigTree::merge(['a' => ['b' => 1]], ['a' => null]));
    }

    public function testReadsWritesAndRemovesByPath(): void
    {
        $tree = ['toxicity' => ['providerDetails' => ['Perspective' => ['apiKey' => 'k']]]];
        $path = ['toxicity', 'providerDetails', 'Perspective', 'apiKey'];

        self::assertSame('k', ConfigTree::get($tree, $path));
        self::assertNull(ConfigTree::get($tree, ['toxicity', 'missing', 'apiKey']));
        self::assertSame('v', ConfigTree::get(ConfigTree::with([], ['a', 'b'], 'v'), ['a', 'b']));
        self::assertSame(
            ['toxicity' => ['providerDetails' => ['Perspective' => []]]],
            ConfigTree::without($tree, $path)
        );
        self::assertSame($tree, ConfigTree::without($tree, ['toxicity', 'missing', 'apiKey']));
    }
}
