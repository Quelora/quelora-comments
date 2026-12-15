<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Doubles;

use Closure;
use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\Extension;
use Quelora\Comments\Extensions\ExtensionHooks;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Extensions\ExtensionSwitch;
use Quelora\Comments\Infrastructure\Database\Migration;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;

/**
 * A test-only extension (specs/gamification.md §11.1): it listens to every domain event and records it, counts its
 * installs, registrations and uninstalls, and registers whatever else a test asks for through the other points.
 * The plugin ships no extension; this one proves the points work.
 */
final class RecordingExtension implements Extension
{
    public const ID = 'recorder';

    /**
     * The events delivered, in order.
     *
     * @var list<DomainEvent>
     */
    public array $events = [];

    public int $installs = 0;

    public int $registrations = 0;

    public int $uninstalls = 0;

    /** The switch the registry handed to settingsControllers(). */
    public ?ExtensionSwitch $switch = null;

    /**
     * Runs on each delivered event, after it is recorded (a test checks what the listener sees at that moment).
     *
     * @var (Closure(DomainEvent): void)|null
     */
    public ?Closure $onEvent = null;

    /**
     * @param string                               $id         The extension id.
     * @param list<Migration>                      $migrations Its migrations.
     * @param (Closure(ExtensionHooks): void)|null $points     Registers the other points the test needs.
     * @param list<AdminController>                $settings   Its settings controllers.
     */
    public function __construct(
        private string $id = self::ID,
        private array $migrations = [],
        private ?Closure $points = null,
        private array $settings = []
    ) {
    }

    /**
     * The extension registered straight into the points, as the registry's boot() does for an enabled extension.
     *
     * @param (Closure(ExtensionHooks): void)|null $points
     */
    public static function into(ExtensionPoints $extensionPoints, ?Closure $points = null): self
    {
        $extension = new self(self::ID, [], $points);
        $extension->register(new ExtensionHooks($extensionPoints, self::ID));

        return $extension;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function migrations(): array
    {
        return $this->migrations;
    }

    public function install(): void
    {
        ++$this->installs;
    }

    public function settingsControllers(ExtensionSwitch $switch): array
    {
        $this->switch = $switch;

        return $this->settings;
    }

    public function register(ExtensionHooks $hooks): void
    {
        ++$this->registrations;
        $hooks->on('*', function (DomainEvent $event): void {
            $this->events[] = $event;
            if (null !== $this->onEvent) {
                ($this->onEvent)($event);
            }
        });
        if (null !== $this->points) {
            ($this->points)($hooks);
        }
    }

    public function uninstall(): void
    {
        ++$this->uninstalls;
    }

    /**
     * The delivered events of one type.
     *
     * @return list<DomainEvent>
     */
    public function eventsOf(string $type): array
    {
        return array_values(array_filter(
            $this->events,
            static fn (DomainEvent $event): bool => $type === $event->type
        ));
    }

    /**
     * The types of the delivered events, in order.
     *
     * @return list<string>
     */
    public function types(): array
    {
        return array_map(static fn (DomainEvent $event): string => $event->type, $this->events);
    }
}
