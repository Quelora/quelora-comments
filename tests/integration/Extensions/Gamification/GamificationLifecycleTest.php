<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions\Gamification;

use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Extensions\ExtensionRegistry;
use Quelora\Comments\Extensions\Gamification\Api\ClaimController;
use Quelora\Comments\Extensions\Gamification\Api\MemberReadsController;
use Quelora\Comments\Extensions\Gamification\Api\ShopController;
use Quelora\Comments\Extensions\Gamification\Engine\RelevelJob;
use Quelora\Comments\Extensions\Gamification\Engine\TickJob;
use Quelora\Comments\Extensions\Gamification\GamificationConfig;
use Quelora\Comments\Extensions\Gamification\GamificationExtension;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\Packs\PackImportJob;
use Quelora\Comments\Infrastructure\Database\SystemClock;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Plugin;
use WP_UnitTestCase;

/**
 * The gamification extension as the plugin builds it (specs/gamification.md §11.1, §11.2, §11.3, §11.5): known but
 * off by default, so it has no table, no listener and no job; the switches option is written once, so a site that
 * never turns it on pays no query for it; turning it on creates its tables and writes the defaults once; its
 * uninstall drops its tables and options.
 */
final class GamificationLifecycleTest extends WP_UnitTestCase
{
    public function test_off_by_default_it_registers_nothing_and_has_no_table(): void
    {
        global $wpdb;
        $points = new ExtensionPoints(static function (): void {
        });
        $registry = Plugin::extensions($wpdb, new WordPressOptionStore(), $points);

        $registry->boot();

        $this->assertArrayHasKey(GamificationExtension::ID, $registry->known());
        $this->assertFalse($registry->isEnabled(GamificationExtension::ID));
        foreach (DomainEvent::TYPES as $type) {
            $this->assertFalse($points->hasListeners($type), $type);
        }
        $this->assertSame([], $points->jobs());
        $this->assertSame([], $points->publicControllers());
        $this->assertSame([], $this->realTables());
        $this->assertFalse(get_option(GamificationConfig::OPTION));
    }

    public function test_the_switches_option_is_written_once_so_later_boots_read_nothing(): void
    {
        global $wpdb;
        delete_option(OptionNames::EXTENSIONS);
        $plugin = Plugin::create(QUELORA_COMMENTS_FILE, $wpdb);

        $plugin->bootExtensions();
        $this->assertSame([], get_option(OptionNames::EXTENSIONS));
        $this->assertArrayHasKey(OptionNames::EXTENSIONS, wp_load_alloptions(), 'Autoloaded.');

        $next = Plugin::create(QUELORA_COMMENTS_FILE, $wpdb);
        $queries = $wpdb->num_queries;
        $next->bootExtensions();
        $this->assertSame($queries, $wpdb->num_queries);
    }

    public function test_activation_writes_the_switches_option(): void
    {
        global $wpdb;
        delete_option(OptionNames::EXTENSIONS);

        Plugin::create(QUELORA_COMMENTS_FILE, $wpdb)->activate();

        $this->assertSame([], get_option(OptionNames::EXTENSIONS));
    }

    public function test_turning_it_on_creates_the_tables_and_the_defaults_once(): void
    {
        global $wpdb;
        $registry = $this->registry();

        $registry->enable(GamificationExtension::ID);
        $tables = new GamificationTables($wpdb->prefix);
        $wpdb->update($tables->name(GamificationTables::RULES), ['xpReward' => 7], ['actionType' => 'COMMENT_CREATED']);
        $config = get_option(GamificationConfig::OPTION);
        $registry->disable(GamificationExtension::ID);
        $registry->enable(GamificationExtension::ID);

        $this->assertSame(3, (int) get_option(OptionNames::extensionSchema(GamificationExtension::ID)));
        $this->assertSame(7, $this->rows($tables, GamificationTables::RULES));
        $this->assertSame(7, $this->rows($tables, GamificationTables::LEVELS));
        $this->assertSame(0, $this->rows($tables, GamificationTables::QUESTS));
        $this->assertSame(0, $this->rows($tables, GamificationTables::SHOP_ITEMS));
        $this->assertSame('7', $wpdb->get_var($wpdb->prepare(
            'SELECT xpReward FROM %i WHERE actionType = %s',
            $tables->name(GamificationTables::RULES),
            'COMMENT_CREATED'
        )), 'Turning it on again overwrites nothing.');
        $this->assertSame($config, get_option(GamificationConfig::OPTION));
        $this->assertIsArray($config);
        $this->assertSame(['name' => 'Coins', 'singularName' => 'Coin', 'symbol' => '🪙'], array_diff_key(
            $config['currency'],
            ['translations' => true]
        ));
        $this->assertSame(['name' => 'Moedas', 'singularName' => 'Moeda'], $config['currency']['translations']['pt']);
        $this->assertSame(['gifRequiresItem' => false], $config['effects']);
        $this->assertSame(
            ['Novice', 'Seed', 'Thread Walker', 'Signal Raiser', 'Master', 'Lore Keeper', 'Oracle'],
            $wpdb->get_col($wpdb->prepare(
                'SELECT name FROM %i ORDER BY sort_order',
                $tables->name(GamificationTables::LEVELS)
            ))
        );
    }

    public function test_once_on_it_listens_and_registers_its_jobs(): void
    {
        global $wpdb;
        $this->registry()->enable(GamificationExtension::ID);
        $points = new ExtensionPoints(static function (): void {
        });

        Plugin::extensions($wpdb, new WordPressOptionStore(), $points)->boot();

        $this->assertTrue($points->hasListeners(DomainEvent::COMMENT_CREATED));
        $this->assertTrue($points->hasListeners(DomainEvent::LIKE_REMOVED));
        // The erasure's sweep and the leaderboard (task 7.9, §11.4).
        $this->assertTrue($points->hasListeners(DomainEvent::PROFILE_ERASED));
        $this->assertTrue($points->hasListeners(DomainEvent::ACCOUNT_DELETED));
        $jobs = [];
        foreach ($points->jobs() as $job) {
            $jobs[$job->type] = $job->recurrence;
        }
        $this->assertSame([TickJob::TYPE => JobScheduler::EVERY_MINUTE], $jobs, 'No relevel without a job queue.');
        $routes = $points->publicControllers();
        $this->assertCount(3, $routes);
        $this->assertInstanceOf(MemberReadsController::class, $routes[0]);
        $this->assertInstanceOf(ClaimController::class, $routes[1]);
        $this->assertInstanceOf(ShopController::class, $routes[2]);
        // Pack import included (task 7.5), and the translation route (task 7.10).
        $this->assertCount(9, $points->adminControllers());
    }

    public function test_the_tick_is_due_only_with_pending_events(): void
    {
        global $wpdb;
        $this->registry()->enable(GamificationExtension::ID);
        $points = new ExtensionPoints(static function (): void {
        });
        $queue = new JobQueue(
            new JobRepository($wpdb, new TableRegistry($wpdb->prefix)),
            new JobRegistry(),
            ObjectIdGenerator::fromSystem(),
            new SystemClock()
        );
        Plugin::extensions($wpdb, new WordPressOptionStore(), $points, $queue)->boot();
        $types = array_map(static fn ($job): string => $job->type, $points->jobs());
        $tick = $points->jobs()[0];

        $this->assertSame([TickJob::TYPE, RelevelJob::TYPE, PackImportJob::TYPE], $types);
        $this->assertFalse(($tick->due ?? $this->fail('No due check.'))());
    }

    public function test_uninstall_drops_its_tables_and_options(): void
    {
        global $wpdb;
        $registry = $this->registry();
        $registry->enable(GamificationExtension::ID);
        update_option(TickJob::PRUNED_OPTION, '2026-12-09', false);
        $tables = (new GamificationTables($wpdb->prefix))->all();
        $this->assertSame($tables, array_values(array_filter($tables, [$this, 'readable'])));

        // What uninstall.php runs with the data opt-in (UninstallTest covers the opt-in itself).
        $registry->uninstall();

        $this->assertSame([], array_values(array_filter($tables, [$this, 'readable'])));
        $this->assertFalse(get_option(GamificationConfig::OPTION));
        $this->assertFalse(get_option(TickJob::PRUNED_OPTION));
        $this->assertFalse(get_option(OptionNames::extensionSchema(GamificationExtension::ID)));
    }

    /**
     * Whether a table can be read (the test suite's tables are temporary: SHOW TABLES does not list them).
     */
    public function readable(string $table): bool
    {
        global $wpdb;
        $suppressed = $wpdb->suppress_errors(true);
        $result = $wpdb->query($wpdb->prepare('SELECT 1 FROM %i LIMIT 0', $table));
        $wpdb->suppress_errors($suppressed);

        return false !== $result;
    }

    private function registry(): ExtensionRegistry
    {
        global $wpdb;

        return Plugin::extensions($wpdb, new WordPressOptionStore(), new ExtensionPoints(static function (): void {
        }));
    }

    /**
     * The extension's tables that exist as real (not temporary) tables.
     *
     * @return list<string>
     */
    private function realTables(): array
    {
        global $wpdb;

        return array_values(array_intersect(
            (new GamificationTables($wpdb->prefix))->all(),
            $wpdb->get_col($wpdb->prepare(
                'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() '
                . 'AND TABLE_NAME LIKE %s',
                $wpdb->esc_like($wpdb->prefix . 'quelora_gamification_') . '%'
            ))
        ));
    }

    private function rows(GamificationTables $tables, string $base): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $tables->name($base)));
    }
}
