<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Extensions\Gamification;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Extensions\Gamification\Engine\Level;
use Quelora\Comments\Extensions\Gamification\Engine\LevelLadder;

/**
 * Levels by threshold (specs/gamification.md §4.6): the level of an amount of XP, and which changes are promotions.
 */
final class LevelLadderTest extends TestCase
{
    public function testTheLevelIsTheHighestThresholdReached(): void
    {
        $ladder = self::ladder();

        $this->assertNull($ladder->levelFor(-5));
        $this->assertSame('novice', $ladder->levelFor(0)?->id);
        $this->assertSame('novice', $ladder->levelFor(99_999)?->id);
        $this->assertSame('seed', $ladder->levelFor(100_000)?->id);
        $this->assertSame('walker', $ladder->levelFor(9_000_000)?->id);
        $ids = array_map(static fn (Level $level): string => $level->id, $ladder->all());
        $this->assertSame(['novice', 'seed', 'walker'], $ids);
        $this->assertNull((new LevelLadder([]))->levelFor(10));
    }

    public function testPromotions(): void
    {
        $ladder = self::ladder();
        $seed = $ladder->byId('seed');
        $novice = $ladder->byId('novice');

        $this->assertTrue($ladder->isPromotion('novice', $seed));
        $this->assertTrue($ladder->isPromotion(null, $seed), 'From no level, measured against the lowest.');
        $this->assertFalse($ladder->isPromotion(null, $novice), 'Reaching the lowest level is not a promotion.');
        $this->assertFalse($ladder->isPromotion('seed', $novice), 'A demotion.');
        $this->assertFalse($ladder->isPromotion('seed', $seed));
        $this->assertFalse($ladder->isPromotion('deleted', $seed), 'An unknown stored level is not compared.');
        $this->assertFalse($ladder->isPromotion('novice', null));
    }

    private static function ladder(): LevelLadder
    {
        return new LevelLadder([
            new Level('walker', 'Thread Walker', 250_000),
            new Level('novice', 'Novice', 0),
            new Level('seed', 'Seed', 100_000),
        ]);
    }
}
