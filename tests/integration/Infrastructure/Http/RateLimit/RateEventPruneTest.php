<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Http\RateLimit;

use Quelora\Comments\Infrastructure\Database\HookGuard;
use Quelora\Comments\Infrastructure\Database\Repository\RateEventRepository;
use Quelora\Comments\Infrastructure\Database\Repository\ReadCountRepository;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateEventPrune;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateWindow;
use Quelora\Comments\Infrastructure\Http\RateLimit\ReadBucket;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Unit\Doubles\FixedClock;
use WP_UnitTestCase;

/**
 * The hourly prune of the rate events table (decision D88): windows that started before the longest limiter window
 * are deleted, in batches until none is left, and the newer ones stay; the event is scheduled once, on activation
 * and on `init`, and removed on deactivation.
 */
final class RateEventPruneTest extends WP_UnitTestCase
{
    /** 2026-12-05 00:00:00 UTC, in epoch milliseconds. */
    private const NOW = 1796428800000;

    private RateEventRepository $events;

    private FixedClock $clock;

    /** @var list<string> */
    private array $reports = [];

    private bool $switched = false;

    public function set_up(): void
    {
        parent::set_up();
        global $wpdb;
        $this->events = new RateEventRepository($wpdb, new TableRegistry($wpdb->prefix));
        $this->clock = new FixedClock(self::NOW);
        RateEventPrune::unschedule();
    }

    public function tear_down(): void
    {
        RateEventPrune::unschedule();
        parent::tear_down();
    }

    public function test_windows_older_than_the_longest_window_are_deleted_in_batches(): void
    {
        $now = intdiv(self::NOW, 1000);
        $old = [];
        for ($i = 0; $i < 5; ++$i) {
            $old[] = new RateWindow(str_repeat((string) $i, 64), $now - 61 - $i * 60);
        }
        $current = [new RateWindow(str_repeat('a', 64), $now - 60), new RateWindow(str_repeat('b', 64), $now - 2)];
        $this->events->add($old);
        $this->events->add($current);

        $this->assertSame(5, $this->prune()->prune());

        $this->assertSame([0, 0, 0, 0, 0], $this->events->counts($old));
        $this->assertSame([1, 1], $this->events->counts($current), 'Windows a limiter still reads stay.');
        $this->assertSame(0, $this->prune()->prune(), 'Running again deletes nothing.');
    }

    public function test_read_counts_are_kept_for_their_retention(): void
    {
        global $wpdb;
        $reads = new ReadCountRepository($wpdb, new TableRegistry($wpdb->prefix));
        $now = intdiv(self::NOW, 1000);
        $bucket = (string) ReadBucket::of('203.0.113.7');
        foreach ([$now - 86400 - 60, $now - 86400 - 120, $now - 86400, $now - 3600] as $minute) {
            $reads->add($bucket, $minute);
        }

        $this->assertSame(2, $this->prune()->prune(), 'Older than 24 hours.');
        $this->assertSame([0, 2], $reads->counts($bucket, $now, $now - 86400));

        add_filter(RateEventPrune::RETENTION_FILTER, static fn (): int => 60);
        $this->assertSame(RateEventPrune::MIN_READ_RETENTION, RateEventPrune::readRetention(), 'At least an hour.');
        $this->assertSame(1, $this->prune()->prune());
        add_filter(RateEventPrune::RETENTION_FILTER, static fn (): string => 'a week', 20);
        $this->assertSame(RateEventPrune::READ_RETENTION, RateEventPrune::readRetention(), 'Not a number.');
    }

    public function test_the_cron_callback_prunes_and_skips_another_site(): void
    {
        $window = new RateWindow(str_repeat('c', 64), intdiv(self::NOW, 1000) - 3600);
        $this->events->add([$window]);

        $this->switched = true;
        $this->prune()->run();
        $this->assertSame([1], $this->events->counts([$window]), 'Not while another site is current.');

        $this->switched = false;
        $this->prune()->run();
        $this->assertSame([0], $this->events->counts([$window]));
        $this->assertSame([], $this->reports);
    }

    public function test_the_event_is_scheduled_once_hourly_and_removed(): void
    {
        $prune = $this->prune();

        $prune->schedule();
        $first = wp_next_scheduled(RateEventPrune::HOOK);
        $prune->schedule();

        $this->assertIsInt($first);
        $this->assertSame($first, wp_next_scheduled(RateEventPrune::HOOK), 'Scheduling again changes nothing.');
        $this->assertSame('hourly', wp_get_schedule(RateEventPrune::HOOK));
        RateEventPrune::unschedule();
        $this->assertFalse(wp_next_scheduled(RateEventPrune::HOOK));
    }

    public function test_activation_schedules_the_event_and_deactivation_removes_it(): void
    {
        global $wpdb;
        $plugin = Plugin::create(QUELORA_COMMENTS_FILE, $wpdb);

        $plugin->activate();
        $this->assertSame('hourly', wp_get_schedule(RateEventPrune::HOOK));

        $plugin->deactivate();
        $this->assertFalse(wp_next_scheduled(RateEventPrune::HOOK));
    }

    private function prune(): RateEventPrune
    {
        return new RateEventPrune(
            $this->events,
            $this->clock,
            new HookGuard(
                function (string $line): void {
                    $this->reports[] = $line;
                },
                fn (): bool => $this->switched
            ),
            2
        );
    }
}
