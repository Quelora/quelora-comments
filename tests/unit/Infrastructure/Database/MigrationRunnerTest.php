<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Database;

use ArrayObject;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Database\Migration;
use Quelora\Comments\Infrastructure\Database\MigrationFailed;
use Quelora\Comments\Infrastructure\Database\MigrationRunner;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryLock;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\RecordingMigration;

/**
 * Covers ordering, version recording, locking and failure handling of the migration runner.
 */
final class MigrationRunnerTest extends TestCase
{
    private InMemoryOptionStore $options;
    private InMemoryLock $lock;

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

    public function testRecordsVersionZeroWhenThereAreNoMigrations(): void
    {
        $runner = $this->runner([]);

        self::assertTrue($runner->needsMigration());
        self::assertSame(0, $runner->migrate());
        self::assertSame(0, $this->options->get(OptionNames::SCHEMA_VERSION));
        self::assertTrue($this->options->autoload[OptionNames::SCHEMA_VERSION]);
        self::assertFalse($runner->needsMigration());
    }

    public function testAppliesPendingMigrationsInVersionOrder(): void
    {
        $runner = $this->runner([$this->migration(3), $this->migration(1), $this->migration(2)]);

        self::assertSame(3, $runner->targetVersion());
        self::assertSame(3, $runner->migrate());
        self::assertSame([1, 2, 3], $this->log->getArrayCopy());
        self::assertSame(3, $runner->storedVersion());
        self::assertFalse($runner->needsMigration());
    }

    public function testSkipsMigrationsAlreadyApplied(): void
    {
        $this->options->set(OptionNames::SCHEMA_VERSION, '2', true);
        $runner = $this->runner([$this->migration(1), $this->migration(2), $this->migration(3)]);

        self::assertTrue($runner->needsMigration());
        self::assertSame(3, $runner->migrate());
        self::assertSame([3], $this->log->getArrayCopy());
    }

    public function testReadsTheStoredVersionAgainUnderTheLock(): void
    {
        // This request loaded version 1; another process migrated to 3 before this one took the lock.
        $this->options->set(OptionNames::SCHEMA_VERSION, 3, true);
        $this->options->cached[OptionNames::SCHEMA_VERSION] = 1;
        $runner = $this->runner([$this->migration(1), $this->migration(2), $this->migration(3)]);

        self::assertTrue($runner->needsMigration(), 'The cached version is behind.');
        self::assertSame(3, $runner->migrate());
        self::assertSame([], $this->log->getArrayCopy(), 'Nothing runs twice.');
        self::assertSame(3, $this->options->values[OptionNames::SCHEMA_VERSION]);
    }

    public function testNeverRecordsAnOlderVersionThanTheStoredOne(): void
    {
        // Code still shipping migration 1 runs after newer code already migrated to 3 (a deploy in progress).
        $this->options->set(OptionNames::SCHEMA_VERSION, 3, true);
        $this->options->cached[OptionNames::SCHEMA_VERSION] = 0;
        $runner = $this->runner([$this->migration(1)]);

        self::assertSame(3, $runner->migrate());
        self::assertSame([], $this->log->getArrayCopy());
        self::assertSame(3, $this->options->values[OptionNames::SCHEMA_VERSION]);
    }

    public function testDoesNothingWhileAnotherProcessHoldsTheLock(): void
    {
        $this->lock->held = true;
        $runner = $this->runner([$this->migration(1)]);

        self::assertNull($runner->migrate());
        self::assertSame([], $this->log->getArrayCopy());
        self::assertNull($runner->storedVersion());
        self::assertTrue($this->lock->held, 'The other process keeps its lock.');
    }

    public function testStopsAtTheFailingMigrationAndKeepsTheLastAppliedVersion(): void
    {
        $runner = $this->runner([$this->migration(1), $this->migration(2, true), $this->migration(3)]);

        try {
            $runner->migrate();
            self::fail('MigrationFailed was not thrown.');
        } catch (MigrationFailed $failure) {
            self::assertSame(2, $failure->version());
            self::assertStringContainsString('Migration 2 failed: Synthetic failure', $failure->getMessage());
        }

        self::assertSame([1], $this->log->getArrayCopy());
        self::assertSame(1, $runner->storedVersion());
        self::assertFalse($this->lock->held, 'The lock is released after a failure.');
    }

    public function testStopsWhenTheLockIsTakenOverDuringARun(): void
    {
        $this->lock->loseAfterRenewals = 1;
        $runner = $this->runner([$this->migration(1), $this->migration(2)]);

        self::assertNull($runner->migrate());
        self::assertSame([1], $this->log->getArrayCopy(), 'Migration 2 is left to the process that holds the lock.');
        self::assertSame(1, $runner->storedVersion());
    }

    public function testRenewsTheLockBeforeEachMigration(): void
    {
        $runner = $this->runner([$this->migration(1), $this->migration(2), $this->migration(3)]);

        self::assertSame(3, $runner->migrate());
        self::assertSame(3, $this->lock->renewals);
    }

    public function testRejectsDuplicateVersions(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->runner([$this->migration(1), $this->migration(1)]);
    }

    public function testRejectsVersionsBelowOne(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->runner([$this->migration(0)]);
    }

    /**
     * @param list<Migration> $migrations
     */
    private function runner(array $migrations): MigrationRunner
    {
        return new MigrationRunner($this->options, $this->lock, $migrations);
    }

    private function migration(int $version, bool $fails = false): RecordingMigration
    {
        return new RecordingMigration($version, $this->log, $fails);
    }
}
