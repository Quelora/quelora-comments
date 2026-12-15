<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Admin\Usage;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Admin\Usage\HostingFacts;
use Quelora\Comments\Admin\Usage\UsageAdvice;
use Quelora\Comments\Admin\Usage\UsageThresholds;

/**
 * The advice keeps its order (object cache, real cron, optional work, Quelora Cloud) and each item's status follows
 * the thresholds; Quelora Cloud is recommended only once the cheaper steps are in place (specs/usage-capacity.md §5).
 */
final class UsageAdviceTest extends TestCase
{
    private const MB = 1048576;

    /**
     * @param array<string, int> $week
     * @return array<string, string>
     */
    private static function statuses(HostingFacts $facts, array $week, bool $cloud = false): array
    {
        $advice = new UsageAdvice($facts, $week + ['requestsPerDay' => 0, 'timeMs' => 0, 'memoryKb' => 0,
            'overdue' => 0, 'backlog' => 0, 'lateness' => 0, 'callsPerDay' => 0], $cloud);

        return array_column($advice->items(), 'status', 'id');
    }

    private static function facts(bool $cache = false, bool $disabled = false, ?int $overdue = 0): HostingFacts
    {
        return new HostingFacts($cache, false, $disabled, $overdue, 256 * self::MB);
    }

    public function testAQuietSiteNeedsNothing(): void
    {
        self::assertSame(
            ['object_cache' => 'info', 'real_cron' => 'info', 'optional_work' => 'good', 'cloud' => 'info'],
            self::statuses(self::facts(), ['requestsPerDay' => 300, 'timeMs' => 40])
        );
    }

    public function testABusySiteIsSentToTheObjectCacheAndARealCronFirst(): void
    {
        $busy = ['requestsPerDay' => UsageThresholds::BUSY_REQUESTS_PER_DAY, 'timeMs' => 80];
        self::assertSame(
            ['object_cache' => 'recommended', 'real_cron' => 'recommended', 'optional_work' => 'good',
                'cloud' => 'info'],
            self::statuses(self::facts(), $busy)
        );
        self::assertSame('recommended', self::statuses(self::facts(), ['timeMs' => 300])['object_cache'], 'Slow.');
        self::assertSame(
            ['object_cache' => 'good', 'real_cron' => 'good'],
            array_slice(self::statuses(self::facts(true, true, 30), $busy), 0, 2)
        );
    }

    public function testCronStatuses(): void
    {
        self::assertSame('critical', self::statuses(self::facts(false, true, 3600), [])['real_cron']);
        self::assertSame('recommended', self::statuses(self::facts(false, true, 900), [])['real_cron']);
        self::assertSame('recommended', self::statuses(self::facts(false, true, null), [])['real_cron']);
        self::assertSame('recommended', self::statuses(self::facts(), ['overdue' => 600])['real_cron']);
        self::assertSame('recommended', self::statuses(self::facts(), ['lateness' => 700])['real_cron']);
        self::assertSame('recommended', self::statuses(self::facts(), ['backlog' => 200])['real_cron']);
        self::assertSame('good', self::statuses(self::facts(false, true, 59), [])['real_cron']);
        self::assertSame('recommended', self::statuses(self::facts(false, true, 59), ['overdue' => 900])['real_cron']);
    }

    public function testManyOutsideCallsAskForLessOptionalWork(): void
    {
        $advice = new UsageAdvice(self::facts(), [
            'requestsPerDay' => 100, 'timeMs' => 10, 'memoryKb' => 0, 'overdue' => 0, 'backlog' => 0,
            'lateness' => 0, 'callsPerDay' => 1200, 'calls.translation' => 1000, 'calls.giphy' => 200,
        ], false);
        $item = $advice->items()[2];

        self::assertSame('optional_work', $item['id']);
        self::assertSame('recommended', $item['status']);
        self::assertSame(
            [['service' => 'translation', 'callsPerDay' => 1000], ['service' => 'giphy', 'callsPerDay' => 200]],
            $item['values']['services']
        );
    }

    public function testQueloraCloudComesLast(): void
    {
        $heavy = ['requestsPerDay' => UsageThresholds::CLOUD_REQUESTS_PER_DAY, 'timeMs' => 120];
        self::assertSame('info', self::statuses(self::facts(), $heavy)['cloud'], 'Cache and cron come first.');
        self::assertSame('info', self::statuses(self::facts(true), $heavy)['cloud'], 'A real cron too.');
        self::assertSame('recommended', self::statuses(self::facts(true, true, 10), $heavy)['cloud']);
        self::assertSame(
            'recommended',
            self::statuses(self::facts(true, true, 10), ['memoryKb' => 200 * 1024])['cloud'],
            'Memory at 78% of the limit.'
        );
        self::assertSame('good', self::statuses(self::facts(), $heavy, true)['cloud'], 'In cloud mode.');
    }

    public function testTheMemoryShare(): void
    {
        $advice = new UsageAdvice(self::facts(), ['memoryKb' => 128 * 1024], false);
        self::assertSame(0.5, $advice->memoryShare());
        $unlimited = new UsageAdvice(new HostingFacts(false, false, false, 0, -1), ['memoryKb' => 999999], false);
        self::assertSame(0.0, $unlimited->memoryShare());
        self::assertSame(['object_cache', 'real_cron', 'optional_work', 'cloud'], UsageAdvice::ITEMS);
    }

    public function testRealCronIsDetectedFromTheConstantAndTheQueue(): void
    {
        self::assertFalse(self::facts(false, false, 0)->realCron(), 'Visits start WP-Cron.');
        self::assertTrue(self::facts(false, true, 120)->realCron());
        self::assertNull(self::facts(false, true, 4000)->realCron(), 'Disabled and late: nothing runs it.');
        self::assertNull(self::facts(false, true, null)->realCron());
    }
}
