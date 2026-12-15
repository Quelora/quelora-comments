<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database;

use ArrayObject;
use Quelora\Comments\Infrastructure\Database\Migration;
use Quelora\Comments\Infrastructure\Database\MigrationRunner;
use Quelora\Comments\Infrastructure\Database\OptionLock;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_UnitTestCase;

/**
 * Covers the migration runner against the WordPress options cache and a real database.
 */
final class MigrationRunnerTest extends WP_UnitTestCase
{
    public function test_reads_a_version_changed_by_another_process_since_the_request_started(): void
    {
        global $wpdb;

        $options = new WordPressOptionStore();
        $options->delete(OptionNames::SCHEMA_VERSION);
        $options->set(OptionNames::SCHEMA_VERSION, '1', true);
        $this->assertSame('1', get_option(OptionNames::SCHEMA_VERSION), 'Loaded into the cache by this request.');

        // Another process migrates to 3: the row changes, this request's cache does not.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- simulates the other process; must bypass the cache.
        $wpdb->update($wpdb->options, ['option_value' => '3'], ['option_name' => OptionNames::SCHEMA_VERSION]);
        $this->assertSame('1', get_option(OptionNames::SCHEMA_VERSION));

        /** @var ArrayObject<int, int> $applied */
        $applied = new ArrayObject();
        $lock = new OptionLock($wpdb, OptionNames::MIGRATION_LOCK, 60, static fn (): int => time());
        $runner = new MigrationRunner(
            $options,
            $lock,
            [$this->migration(1, $applied), $this->migration(2, $applied), $this->migration(3, $applied)]
        );

        $this->assertTrue($runner->needsMigration());
        $this->assertSame(3, $runner->migrate());
        $this->assertSame([], $applied->getArrayCopy(), 'No migration runs twice.');
        $this->assertSame('3', get_option(OptionNames::SCHEMA_VERSION));
    }

    /**
     * @param ArrayObject<int, int> $applied Receives the version when the migration runs.
     */
    private function migration(int $version, ArrayObject $applied): Migration
    {
        return new class ($version, $applied) implements Migration {
            /**
             * @param ArrayObject<int, int> $applied
             */
            public function __construct(private int $version, private ArrayObject $applied)
            {
            }

            public function version(): int
            {
                return $this->version;
            }

            public function up(): void
            {
                $this->applied->append($this->version);
            }
        };
    }
}
