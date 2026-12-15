<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit;

use ArrayObject;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Admin\MigrationErrorNotice;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Lock;
use Quelora\Comments\Infrastructure\Database\Migration;
use Quelora\Comments\Infrastructure\Database\MigrationRunner;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryLock;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\RecordingMigration;

/**
 * Covers how the composition root runs migrations and reports their problems without breaking the request.
 */
final class PluginTest extends TestCase
{
    private InMemoryOptionStore $options;
    private InMemoryLock $lock;
    private int $now = 1_000_000;

    /**
     * Versions applied, in order.
     *
     * @var ArrayObject<int, int>
     */
    private ArrayObject $log;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
        $this->lock = new InMemoryLock();
        $this->log = new ArrayObject();
    }

    public function testRecordsALockDatabaseErrorForAdministrators(): void
    {
        $brokenLock = new class implements Lock {
            public function acquire(): bool
            {
                throw new DatabaseError('Could not create the lock: synthetic');
            }

            public function renew(): bool
            {
                return false;
            }

            public function release(): void
            {
            }
        };

        $this->plugin([], $brokenLock)->migrateIfNeeded();

        self::assertSame('Could not create the lock: synthetic', $this->options->get(OptionNames::MIGRATION_ERROR));
        self::assertFalse($this->options->has(OptionNames::SCHEMA_VERSION));
    }

    public function testWaitsBeforeRetryingAFailedMigrationOnPluginsLoaded(): void
    {
        $plugin = $this->plugin([new RecordingMigration(1, $this->log, true)]);

        $plugin->migrateIfNeeded();
        self::assertSame(1, $this->lock->acquisitions);
        self::assertSame(1_000_300, $this->options->get(OptionNames::MIGRATION_RETRY_AFTER));
        self::assertTrue($this->options->autoload[OptionNames::MIGRATION_RETRY_AFTER]);

        $this->now += 299;
        $plugin->migrateIfNeeded();
        self::assertSame(1, $this->lock->acquisitions, 'No retry during the delay.');

        $this->now += 1;
        $plugin->migrateIfNeeded();
        self::assertSame(2, $this->lock->acquisitions, 'Retried once the delay is over.');
    }

    public function testActivationRetriesAtOnceAndASuccessClearsTheFailure(): void
    {
        $this->plugin([new RecordingMigration(1, $this->log, true)])->migrateIfNeeded();
        self::assertTrue($this->options->has(OptionNames::MIGRATION_ERROR));

        $this->plugin([new RecordingMigration(1, $this->log)])->activate();

        self::assertSame([1], $this->log->getArrayCopy());
        self::assertFalse($this->options->has(OptionNames::MIGRATION_ERROR));
        self::assertFalse($this->options->has(OptionNames::MIGRATION_RETRY_AFTER));
    }

    /**
     * @param list<Migration> $migrations
     */
    private function plugin(array $migrations, ?Lock $lock = null): Plugin
    {
        return new Plugin(
            '/plugin.php',
            new MigrationRunner($this->options, $lock ?? $this->lock, $migrations),
            $this->options,
            new MigrationErrorNotice($this->options),
            fn (): int => $this->now
        );
    }
}
