<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Extensions\Gamification;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Extensions\Gamification\Events\Outcome;

/**
 * The outcome stored on a processed event (specs/gamification.md §3.11), which a revoke reads back.
 */
final class OutcomeTest extends TestCase
{
    public function testItRoundTripsAndKeepsTheSpecKeys(): void
    {
        $outcome = new Outcome('650000000000000000000001', [['quest_id' => 'q', 'periodId' => '2026-12-09']], true);

        $this->assertSame(
            '{"ledger":"650000000000000000000001","quests":[{"quest_id":"q","periodId":"2026-12-09"}],'
            . '"streak":true,"skipped":null}',
            $outcome->toJson()
        );
        $this->assertEquals($outcome, Outcome::fromJson($outcome->toJson()));
        $reversal = new Outcome(null, [], false, null, '650000000000000000000002');
        $this->assertEquals($reversal, Outcome::fromJson($reversal->toJson()));
    }

    public function testAnUnreadableOutcomeIsEmpty(): void
    {
        $this->assertEquals(new Outcome(), Outcome::fromJson(''));
        $this->assertEquals(new Outcome(), Outcome::fromJson('{"ledger": 5, "quests": "x"}'));
        $this->assertSame('daily cap', Outcome::skipped(Outcome::DAILY_CAP)->skipped);
    }
}
