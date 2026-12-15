<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Blocks;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Blocks\BlockOptions;

/**
 * The attributes of the WordPress blocks (specs/blocks.md §3) as the render reads them: defaults, bounds, the
 * attributes each block has, the period's start and the cache key.
 */
final class BlockOptionsTest extends TestCase
{
    public function testDefaults(): void
    {
        $recent = BlockOptions::of(BlockOptions::RECENT_COMMENTS, []);
        $most = BlockOptions::of(BlockOptions::MOST_COMMENTED, []);
        $top = BlockOptions::of(BlockOptions::TOP_COMMENTERS, []);

        $this->assertSame([5, 'all', true, 20], self::values($recent));
        $this->assertSame([5, 'all', false, 0], self::values($most));
        $this->assertSame([5, 'all', true, 0], self::values($top));
        $this->assertSame('quelora-comments/top-commenters', $top->name());
    }

    /**
     * @dataProvider counts
     */
    public function testTheCountStaysWithinItsBounds(mixed $given, int $count): void
    {
        $this->assertSame($count, BlockOptions::of(BlockOptions::TOP_COMMENTERS, ['count' => $given])->count);
    }

    /**
     * @return array<string, array{mixed, int}>
     */
    public static function counts(): array
    {
        return [
            'in range' => [7, 7],
            'numeric text' => ['12', 12],
            'too many' => [100000, BlockOptions::MAX_COUNT],
            'zero' => [0, 1],
            'negative' => [-3, 1],
            'float' => [3.9, 3],
            'text' => ['many', BlockOptions::DEFAULT_COUNT],
            'list' => [[1, 2], BlockOptions::DEFAULT_COUNT],
            'null' => [null, BlockOptions::DEFAULT_COUNT],
        ];
    }

    public function testThePeriodIsOneOfFourAndRecentCommentsHasNone(): void
    {
        $this->assertSame('week', BlockOptions::of(BlockOptions::MOST_COMMENTED, ['period' => 'week'])->period);
        $this->assertSame('year', BlockOptions::of(BlockOptions::TOP_COMMENTERS, ['period' => 'year'])->period);
        $this->assertSame('all', BlockOptions::of(BlockOptions::MOST_COMMENTED, ['period' => 'decade'])->period);
        $this->assertSame('all', BlockOptions::of(BlockOptions::MOST_COMMENTED, ['period' => ['week']])->period);
        $this->assertSame('all', BlockOptions::of(BlockOptions::RECENT_COMMENTS, ['period' => 'week'])->period);
    }

    public function testThePeriodStartsItsDaysBeforeNow(): void
    {
        $now = 1_796_428_800_000;

        $this->assertNull(BlockOptions::of(BlockOptions::MOST_COMMENTED, [])->since($now));
        $this->assertSame(
            $now - 7 * 86_400_000,
            BlockOptions::of(BlockOptions::MOST_COMMENTED, ['period' => 'week'])->since($now)
        );
        $this->assertSame(
            $now - 30 * 86_400_000,
            BlockOptions::of(BlockOptions::TOP_COMMENTERS, ['period' => 'month'])->since($now)
        );
        $this->assertSame(
            $now - 365 * 86_400_000,
            BlockOptions::of(BlockOptions::TOP_COMMENTERS, ['period' => 'year'])->since($now)
        );
    }

    public function testAvatarsAndExcerptsBelongToTheirBlocks(): void
    {
        $this->assertFalse(BlockOptions::of(BlockOptions::RECENT_COMMENTS, ['showAvatars' => false])->avatars);
        $this->assertFalse(BlockOptions::of(BlockOptions::TOP_COMMENTERS, ['showAvatars' => false])->avatars);
        $this->assertFalse(BlockOptions::of(BlockOptions::MOST_COMMENTED, ['showAvatars' => true])->avatars);
        $this->assertSame(0, BlockOptions::of(BlockOptions::RECENT_COMMENTS, ['excerptLength' => 0])->excerptWords);
        $this->assertSame(
            BlockOptions::MAX_EXCERPT,
            BlockOptions::of(BlockOptions::RECENT_COMMENTS, ['excerptLength' => 5000])->excerptWords
        );
        $this->assertSame(0, BlockOptions::of(BlockOptions::TOP_COMMENTERS, ['excerptLength' => 30])->excerptWords);
    }

    public function testTheCacheKeyHoldsEveryOptionAndTheLanguage(): void
    {
        $options = BlockOptions::of(
            BlockOptions::RECENT_COMMENTS,
            ['count' => 3, 'showAvatars' => false, 'excerptLength' => 9]
        );

        $this->assertSame('blocks:recent-comments:3:all:0:9:fr_FR', $options->cacheKey('fr_FR'));
        $this->assertNotSame($options->cacheKey('fr_FR'), $options->cacheKey('de_DE'));
        $this->assertNotSame(
            BlockOptions::of(BlockOptions::TOP_COMMENTERS, ['period' => 'week'])->cacheKey('en_US'),
            BlockOptions::of(BlockOptions::TOP_COMMENTERS, ['period' => 'month'])->cacheKey('en_US')
        );
    }

    /**
     * The options' values: count, period, avatars, excerpt words.
     *
     * @return array{int, string, bool, int}
     */
    private static function values(BlockOptions $options): array
    {
        return [$options->count, $options->period, $options->avatars, $options->excerptWords];
    }
}
