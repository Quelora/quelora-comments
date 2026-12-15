<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Admin;

use Quelora\Comments\Admin\Usage\HostingFacts;
use Quelora\Comments\Admin\Usage\UsageAdvice;
use Quelora\Comments\Admin\Usage\UsageSiteHealth;
use Quelora\Comments\Admin\Usage\UsageThresholds;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\ReadCountRepository;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Http\RateLimit\ReadBucket;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Infrastructure\Usage\UsageDelta;
use Quelora\Comments\Infrastructure\Usage\UsageRepository;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;

/**
 * The Usage tab's routes and the Site Health checks (stage 10, specs/usage-capacity.md §4, §6): administrators only,
 * answered by WordPress in both modes, the advice in its order, the top readers with the block list (10.4), and one
 * Site Health result per condition.
 */
final class UsageTabTest extends AdminRoutesTestCase
{
    private const MB = 1048576;

    public function set_up(): void
    {
        parent::set_up();
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM %i', $wpdb->prefix . TableRegistry::USAGE));
        $wpdb->query($wpdb->prepare(
            'DELETE FROM %i WHERE bucket LIKE %s',
            $wpdb->prefix . TableRegistry::RATE_EVENTS,
            $wpdb->esc_like(ReadBucket::PREFIX) . '%'
        ));
        delete_option(OptionNames::ACCESS);
    }

    public function tear_down(): void
    {
        delete_option(OptionNames::MODE);
        delete_option(OptionNames::ACCESS);
        parent::tear_down();
    }

    private function seed(UsageDelta $delta, int $daysAgo = 0): void
    {
        global $wpdb;
        $hour = intdiv(time() - $daysAgo * 86400, 3600) * 3600;
        (new UsageRepository($wpdb, new TableRegistry($wpdb->prefix)))->add($hour, [$delta]);
    }

    public function test_the_route_is_for_administrators(): void
    {
        $this->logIn('editor');
        $this->assertSame(403, $this->call('GET', '/usage')->get_status());

        $this->logIn('administrator');
        $this->seed(new UsageDelta('rest.threads.read', 11000, 1100, 1100 * 40000, 3300, 0, 40960), 1);
        $this->seed(new UsageDelta('rest.comments.write', 100, 10, 10 * 90000, 120, 0, 51200));
        $this->seed(new UsageDelta('spend.translation', 1500, 0, 0, 0, 90000));
        $response = $this->call('GET', '/usage');

        $this->assertSame(200, $response->get_status());
        $body = $this->body($response);
        $this->assertTrue($body['success']);
        $this->assertSame('local', $body['mode']);
        $this->assertSame(10, $body['sampleRate']);
        $this->assertSame(90, $body['retentionDays']);
        $this->assertCount(2, $body['days'], 'From the first day with data to today.');
        $this->assertSame(11000, $body['days'][0]['reads']);
        $this->assertSame(100, $body['days'][1]['writes']);
        $this->assertSame(1500, $body['days'][1]['calls']['translation']);
        $this->assertSame(['threads', 'comments'], array_column($body['families'], 'family'));
        $this->assertSame(['object_cache', 'real_cron', 'optional_work', 'cloud'], array_column($body['advice'], 'id'));
        $advice = array_column($body['advice'], 'status', 'id');
        $this->assertSame('recommended', $advice['object_cache'], '5,550 requests a day, and no persistent cache.');
        $this->assertSame('good', $advice['optional_work'], '750 calls a day, under the threshold.');
        $this->assertSame(
            ['objectCache', 'apcu', 'cronDisabled', 'realCron', 'cronOverdue', 'memoryLimit'],
            array_keys($body['facts'])
        );
        $this->assertSame(['due', 'oldestSeconds'], array_keys($body['queue']));
    }

    public function test_top_readers_are_for_administrators_and_show_the_block_list(): void
    {
        global $wpdb;
        $reads = new ReadCountRepository($wpdb, new TableRegistry($wpdb->prefix));
        $minute = intdiv(time(), 60) * 60;
        foreach (['203.0.113.7' => 30, '2001:db8::5' => 12, '198.51.100.9' => 4] as $address => $count) {
            $reads->record((string) ReadBucket::of($address), $minute - 120, $count);
        }
        $reads->record((string) ReadBucket::of('198.51.100.9'), $minute - 2 * 86400, 500);
        Plugin::blockList(new WordPressOptionStore())->add('2001:db8::/64', 'range');

        $this->logIn('editor');
        $this->assertSame(403, $this->call('GET', '/usage/readers')->get_status());

        $this->logIn('administrator');
        $body = $this->body($this->call('GET', '/usage/readers'));
        $this->assertTrue($body['success']);
        $this->assertSame('day', $body['window']);
        $this->assertSame(86400, $body['retentionSeconds'], 'The read counts are kept a day by default.');
        $this->assertSame(['hour' => true, 'day' => true, 'week' => false], $body['windows']);
        $this->assertSame(
            [['203.0.113.7', 30, false], ['2001:db8::/64', 12, true], ['198.51.100.9', 4, false]],
            array_map(
                static fn (array $row): array => [$row['address'], $row['reads'], $row['blocked']],
                $body['readers']
            ),
            'Most reads first; an older row is left out; an IPv6 reader is its /64, which the entry covers.'
        );
        $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', $minute - 120), $body['readers'][0]['lastSeen']);

        $hour = $this->body($this->call('GET', '/usage/readers', null, ['window' => 'hour']));
        $this->assertSame('hour', $hour['window']);
        $this->assertCount(3, $hour['readers']);
        $refused = $this->call('GET', '/usage/readers', null, ['window' => 'month']);
        $this->assertSame([400, 'invalid_window'], [$refused->get_status(), $this->body($refused)['code']]);
    }

    public function test_a_longer_read_retention_opens_the_week(): void
    {
        $longer = static fn (): int => 7 * 86400;
        add_filter('quelora_comments_read_counts_retention', $longer);
        $this->logIn('administrator');
        $body = $this->body($this->call('GET', '/usage/readers', null, ['window' => 'week']));
        remove_filter('quelora_comments_read_counts_retention', $longer);

        $this->assertSame(['hour' => true, 'day' => true, 'week' => true], $body['windows']);
        $this->assertSame([], $body['readers']);
    }

    public function test_cloud_mode_answers_the_local_measures(): void
    {
        update_option(OptionNames::MODE, CloudMode::CLOUD);
        $this->logIn('administrator');
        $body = $this->body($this->call('GET', '/usage'));

        $this->assertSame('cloud', $body['mode']);
        $this->assertSame('good', array_column($body['advice'], 'status', 'id')['cloud']);
    }

    public function test_site_health_lists_the_three_checks(): void
    {
        $tests = apply_filters('site_status_tests', ['direct' => [], 'async' => []]);

        foreach ([UsageSiteHealth::OBJECT_CACHE, UsageSiteHealth::CRON, UsageSiteHealth::CAPACITY] as $id) {
            $this->assertArrayHasKey($id, $tests['direct']);
            $result = call_user_func($tests['direct'][$id]['test']);
            $this->assertSame($id, $result['test']);
            $this->assertContains($result['status'], ['good', 'recommended', 'critical']);
            $this->assertStringContainsString('tab=usage', $result['actions']);
        }
    }

    /**
     * @return iterable<string, array{HostingFacts, array<string, int>, bool, string, string, string}>
     */
    public static function conditions(): iterable
    {
        $facts = static fn (bool $cache, bool $disabled, ?int $overdue, int $limit = 256 * self::MB): HostingFacts
            => new HostingFacts($cache, false, $disabled, $overdue, $limit);
        $busy = ['requestsPerDay' => UsageThresholds::BUSY_REQUESTS_PER_DAY, 'timeMs' => 50];
        $heavy = ['requestsPerDay' => UsageThresholds::CLOUD_REQUESTS_PER_DAY, 'timeMs' => 50];
        yield 'quiet' => [$facts(false, false, 0), [], false, 'good', 'good', 'good'];
        yield 'busy without a cache' => [$facts(false, false, 0), $busy, false, 'recommended', 'recommended', 'good'];
        yield 'busy with cache and cron' => [$facts(true, true, 20), $busy, false, 'good', 'good', 'good'];
        yield 'cron stopped' => [$facts(true, true, 7200), [], false, 'good', 'critical', 'good'];
        yield 'many calls' => [$facts(true, true, 20), ['callsPerDay' => 5000], false, 'good', 'good', 'recommended'];
        yield 'heavy, prepared' => [$facts(true, true, 20), $heavy, false, 'good', 'good', 'recommended'];
        yield 'memory critical' => [$facts(true, true, 20), ['memoryKb' => 240 * 1024], false, 'good', 'good',
            'critical'];
        yield 'memory high' => [$facts(true, true, 20), ['memoryKb' => 200 * 1024], false, 'good', 'good',
            'recommended'];
        yield 'cloud mode' => [$facts(false, false, 0), $heavy, true, 'recommended', 'recommended', 'good'];
    }

    /**
     * @dataProvider conditions
     * @param array<string, int> $week
     */
    public function test_site_health_per_condition(
        HostingFacts $facts,
        array $week,
        bool $cloud,
        string $cache,
        string $cron,
        string $capacity
    ): void {
        $week += ['requestsPerDay' => 0, 'timeMs' => 0, 'memoryKb' => 0, 'overdue' => 0, 'backlog' => 0,
            'lateness' => 0, 'callsPerDay' => 0];
        $health = new UsageSiteHealth(static fn (): array => [
            'week' => $week,
            'facts' => $facts,
            'advice' => new UsageAdvice($facts, $week, $cloud),
            'cloud' => $cloud,
        ]);

        $this->assertSame(
            [$cache, $cron, $capacity],
            [$health->objectCache()['status'], $health->cron()['status'], $health->capacity()['status']]
        );
        $this->assertSame('Performance', $health->capacity()['badge']['label']);
    }

    public function test_site_health_says_so_when_the_table_cannot_be_read(): void
    {
        $health = new UsageSiteHealth(static function (): array {
            throw new DatabaseError('Table missing.');
        });

        $this->assertSame('recommended', $health->cron()['status']);
        $this->assertStringContainsString('could not read', $health->cron()['label']);
    }
}
