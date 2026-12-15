<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions\Gamification;

use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\Events\EventMember;

/**
 * Daily caps and streaks count site days (specs/gamification.md §3.1, §4.5, decision D115): on a site in
 * Buenos Aires (UTC-3), 02:00 and 04:00 UTC fall on two different days, so a cap of one comment a day pays both;
 * a third comment the same site day is capped. In UTC all three would share a day.
 */
final class GamificationSiteDayTest extends GamificationTestCase
{
    protected string $zone = 'America/Argentina/Buenos_Aires';

    public function test_the_daily_cap_and_the_streak_follow_the_site_day(): void
    {
        $this->setRule('COMMENT_CREATED', ['dailyLimit' => 1]);
        $recorder = $this->gamification->services()->recorder();
        $member = new EventMember($this->user1['profile']->id, false, $this->user1['userId']);
        $times = ['2026-12-10 02:00:00.000', '2026-12-10 04:00:00.000', '2026-12-10 05:00:00.000'];
        foreach ($times as $index => $at) {
            $recorder->record(new DomainEvent(
                sprintf('%024x', 0x650000 + $index),
                DomainEvent::COMMENT_CREATED,
                $at,
                $member,
                null,
                $this->post->id,
                $this->post->entity,
                sprintf('%024x', 0x660000 + $index)
            ));
        }

        $this->tick();

        $this->assertSame(
            [['EARN', 'COMMENT_CREATED', 2, 150], ['EARN', 'COMMENT_CREATED', 2, 150]],
            $this->ledger($this->user1['profile']->id)
        );
        $row = $this->profileRow($this->user1['profile']->id) ?? [];
        $this->assertSame(['2', '2026-12-10'], [(string) $row['streaks_current'], $row['streaks_lastActionDate']]);
    }
}
