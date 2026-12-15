<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Extensions;

use ArrayObject;
use Closure;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\Extension;
use Quelora\Comments\Extensions\ExtensionFailure;
use Quelora\Comments\Extensions\ExtensionHooks;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Extensions\ExtensionRegistry;
use Quelora\Comments\Infrastructure\Database\Migration;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryLock;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\RecordingExtension;
use Quelora\Comments\Tests\Unit\Doubles\RecordingMigration;
use RuntimeException;

/**
 * The extension registry (specs/gamification.md §11.1 item 1, §11.2, §11.3): discovery, the switch with its own
 * migrations and defaults, boot of the extensions that are on, and uninstall.
 */
final class ExtensionRegistryTest extends TestCase
{
    private InMemoryOptionStore $options;

    private ExtensionPoints $points;

    /** @var array<string, InMemoryLock> */
    private array $locks = [];

    /** @var list<string> */
    private array $log = [];

    private int $now = 1_000_000;

    /** @var ArrayObject<int, int> */
    private ArrayObject $migrated;

    protected function setUp(): void
    {
        $this->options = new InMemoryOptionStore();
        $this->points = new ExtensionPoints(function (string $line): void {
            $this->log[] = $line;
        });
        $this->migrated = new ArrayObject();
    }

    public function testWithoutExtensionsNothingIsReadOrRegistered(): void
    {
        $options = new class implements OptionStore {
            public int $reads = 0;

            public function get(string $name, mixed $default = null): mixed
            {
                ++$this->reads;

                return $default;
            }

            public function has(string $name): bool
            {
                ++$this->reads;

                return false;
            }

            public function set(string $name, mixed $value, bool $autoload): void
            {
            }

            public function delete(string $name): void
            {
            }

            public function forget(string $name): void
            {
            }
        };
        $registry = new ExtensionRegistry(
            $options,
            $this->points,
            fn (string $name) => $this->lock($name),
            function (string $line): void {
                $this->log[] = $line;
            },
            fn (): int => $this->now,
            [],
            static fn (array $extensions): array => $extensions
        );

        $registry->boot();

        self::assertSame([], $registry->known());
        self::assertSame([], $registry->settingsControllers());
        self::assertFalse($registry->isEnabled('anything'));
        self::assertSame(0, $options->reads);
        self::assertFalse($this->points->hasListeners(DomainEvent::COMMENT_CREATED));
    }

    public function testDiscoveryKeepsWellFormedUniqueIds(): void
    {
        $registry = $this->registry([], static fn (array $own): array => [
            ...$own,
            new RecordingExtension('rewards'),
            new RecordingExtension('rewards'),
            new RecordingExtension('Bad Id'),
            'not an extension',
        ]);

        self::assertSame(['rewards'], array_keys($registry->known()));
        self::assertCount(2, $this->log);
    }

    public function testAFilterMayReturnOneExtension(): void
    {
        $registry = $this->registry([], static fn (): Extension => new RecordingExtension('solo'));

        self::assertSame(['solo'], array_keys($registry->known()));
    }

    public function testEnablingRunsTheOwnMigrationsThenTheDefaultsThenStoresTheSwitch(): void
    {
        $extension = new RecordingExtension('rewards', [$this->migration(1), $this->migration(2)]);
        $registry = $this->registry([$extension]);

        self::assertFalse($registry->isEnabled('rewards'));
        $registry->enable('rewards');

        self::assertSame([1, 2], $this->migrated->getArrayCopy());
        self::assertSame(1, $extension->installs);
        self::assertTrue($registry->isEnabled('rewards'));
        self::assertSame(['rewards' => ['enabled' => true]], $this->options->get(OptionNames::EXTENSIONS));
        self::assertTrue($this->options->autoload[OptionNames::EXTENSIONS]);
        self::assertSame(2, $this->options->get(OptionNames::extensionSchema('rewards')));
        self::assertSame(
            0,
            $this->options->get(OptionNames::SCHEMA_VERSION, 0),
            "The plugin's own schema version is not touched."
        );
        self::assertSame(1, $this->lock(OptionNames::extensionLock('rewards'))->acquisitions);
    }

    public function testEnablingTwiceRunsNoMigrationAgain(): void
    {
        $extension = new RecordingExtension('rewards', [$this->migration(1)]);
        $registry = $this->registry([$extension]);

        $registry->enable('rewards');
        $registry->enable('rewards');

        self::assertSame([1], $this->migrated->getArrayCopy());
        self::assertSame(2, $extension->installs);
    }

    public function testAFailedMigrationLeavesTheExtensionOff(): void
    {
        $extension = new RecordingExtension('rewards', [new RecordingMigration(1, $this->migrated, true)]);
        $registry = $this->registry([$extension]);

        try {
            $registry->enable('rewards');
            self::fail('The failure reaches the caller.');
        } catch (ExtensionFailure $failure) {
            self::assertStringContainsString('rewards', $failure->getMessage());
        }
        self::assertFalse($registry->isEnabled('rewards'));
        self::assertSame(0, $extension->installs);
    }

    public function testMigrationsRunningElsewhereAreReported(): void
    {
        $registry = $this->registry([new RecordingExtension('rewards', [$this->migration(1)])]);
        $this->lock(OptionNames::extensionLock('rewards'))->held = true;

        $this->expectException(ExtensionFailure::class);
        $registry->enable('rewards');
    }

    public function testAnUnknownExtensionCannotBeEnabled(): void
    {
        $this->expectException(ExtensionFailure::class);

        $this->registry([])->enable('ghost');
    }

    public function testBootRegistersOnlyTheExtensionsThatAreOn(): void
    {
        $on = new RecordingExtension('on');
        $off = new RecordingExtension('off');
        $registry = $this->registry([$on, $off]);
        $registry->enable('on');
        $registry->enable('off');
        $registry->switchOf('off')->disable();

        $registry->boot();

        self::assertSame(1, $on->registrations);
        self::assertSame(0, $off->registrations);
        self::assertTrue($registry->switchOf('on')->isEnabled());
        self::assertFalse($registry->switchOf('off')->isEnabled());
        self::assertTrue($this->points->hasListeners(DomainEvent::LIKE_ADDED));
    }

    public function testASwitchStoredForAnExtensionNoLongerKnownIsIgnored(): void
    {
        $this->options->set(OptionNames::EXTENSIONS, ['gone' => ['enabled' => true]], true);

        self::assertFalse($this->registry([new RecordingExtension('rewards')])->isEnabled('gone'));
    }

    public function testBootRunsTheMigrationsANewVersionBrought(): void
    {
        $this->options->set(OptionNames::EXTENSIONS, ['rewards' => ['enabled' => true]], true);
        $this->options->set(OptionNames::extensionSchema('rewards'), 1, true);
        $extension = new RecordingExtension('rewards', [$this->migration(1), $this->migration(2)]);

        $this->registry([$extension])->boot();

        self::assertSame([2], $this->migrated->getArrayCopy());
        self::assertSame(1, $extension->registrations);
    }

    public function testAMigrationThatFailsAtBootLeavesTheExtensionOutAndWaitsBeforeRetrying(): void
    {
        $this->options->set(OptionNames::EXTENSIONS, ['rewards' => ['enabled' => true]], true);
        $failing = new RecordingMigration(1, $this->migrated, true);
        $extension = new RecordingExtension('rewards', [$failing]);

        $this->registry([$extension])->boot();
        self::assertSame(0, $extension->registrations);
        self::assertSame($this->now + 300, $this->options->get(OptionNames::extensionRetryAfter('rewards')));
        self::assertCount(1, $this->log);

        // Within the delay nothing runs; after it the migration is tried again.
        $this->now += 299;
        $this->registry([$extension])->boot();
        self::assertCount(1, $this->log);
        $this->now += 2;
        $this->registry([$extension])->boot();
        self::assertCount(2, $this->log);
        self::assertSame(0, $extension->registrations);
    }

    public function testAnExtensionThatFailsToRegisterIsLoggedAndTheOthersBoot(): void
    {
        $broken = new RecordingExtension('broken', [], static function (ExtensionHooks $hooks): void {
            throw new RuntimeException('no');
        });
        $fine = new RecordingExtension('fine');
        $registry = $this->registry([$broken, $fine]);
        $registry->enable('broken');
        $registry->enable('fine');

        $registry->boot();

        self::assertSame(1, $fine->registrations);
        self::assertStringContainsString('extension broken, register failed: RuntimeException', $this->log[0]);
    }

    public function testSettingsControllersComeFromEveryKnownExtensionWithItsSwitch(): void
    {
        $extension = new RecordingExtension('rewards');
        $registry = $this->registry([$extension]);

        self::assertSame([], $registry->settingsControllers());
        self::assertNotNull($extension->switch);
        $extension->switch->enable();
        self::assertTrue($registry->isEnabled('rewards'));
        self::assertSame(1, $extension->installs);
    }

    public function testTheSwitchesOptionIsWrittenOnceWhenAnExtensionIsKnown(): void
    {
        $this->registry([])->ensureSwitches();
        self::assertFalse($this->options->has(OptionNames::EXTENSIONS), 'Nothing known: nothing written.');

        $registry = $this->registry([new RecordingExtension('rewards')]);
        $registry->ensureSwitches();
        self::assertSame([], $this->options->get(OptionNames::EXTENSIONS));
        self::assertTrue($this->options->autoload[OptionNames::EXTENSIONS] ?? false);

        $registry->enable('rewards');
        $registry->ensureSwitches();
        self::assertSame(['rewards' => ['enabled' => true]], $this->options->get(OptionNames::EXTENSIONS));
    }

    public function testUninstallRemovesEachExtensionsDataAndTheRegistrysOptions(): void
    {
        $extension = new RecordingExtension('rewards', [$this->migration(1)]);
        $registry = $this->registry([$extension]);
        $registry->enable('rewards');
        $this->options->set(OptionNames::EXTENSIONS, [
            'rewards' => ['enabled' => true],
            'removed' => ['enabled' => false],
        ], true);
        $this->options->set(OptionNames::extensionSchema('removed'), 3, true);
        $this->options->set(OptionNames::extensionRetryAfter('rewards'), 5, false);

        $registry->uninstall();

        self::assertSame(1, $extension->uninstalls);
        self::assertSame([], $this->options->values);
    }

    /**
     * @param list<Extension>                      $builtIn
     * @param (Closure(list<Extension>): mixed)|null $discover
     */
    private function registry(array $builtIn, ?Closure $discover = null): ExtensionRegistry
    {
        return new ExtensionRegistry(
            $this->options,
            $this->points,
            fn (string $name) => $this->lock($name),
            function (string $line): void {
                $this->log[] = $line;
            },
            fn (): int => $this->now,
            $builtIn,
            $discover
        );
    }

    private function lock(string $name): InMemoryLock
    {
        return $this->locks[$name] ??= new InMemoryLock();
    }

    private function migration(int $version): Migration
    {
        return new RecordingMigration($version, $this->migrated);
    }
}
