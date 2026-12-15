<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions;

use Closure;
use InvalidArgumentException;
use Quelora\Comments\Cloud\Export\ExportFiles;
use Quelora\Comments\Cloud\Export\ExportSource;
use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Jobs\JobRegistry;
use Throwable;

/**
 * What the enabled extensions registered in this request (through ExtensionHooks), and the core's way to apply it:
 * the nine points of specs/gamification.md §11.1 and the export sources of stage 5.6. One instance is shared by the
 * services that read it; it fills at `plugins_loaded` (ExtensionRegistry::boot()) and is read later, so the services
 * built before then still see it.
 *
 * With no extension on, every list is empty and every method returns its input untouched without calling anything:
 * the core's queries, responses and `configVersion` stay exactly as they are without extensions.
 *
 * An extension's callback that throws is reported to the server's log (its class and place, no message, which may
 * quote member data) and skipped: a listener after the commit, a filter or a decorator never breaks the member's
 * request. Routes and jobs have their own error handling (the request pipelines, the job runner).
 */
final class ExtensionPoints
{
    /** @var array<string, list<array{string, Closure(DomainEvent): void}>> Listeners by event type (`*`: all). */
    private array $listeners = [];

    /** @var list<array{string, Closure(): list<Controller>}> */
    private array $publicRoutes = [];

    /** @var list<array{string, Closure(): list<AdminController>}> */
    private array $adminRoutes = [];

    /** @var list<ExtensionJob> */
    private array $jobs = [];

    /** @var list<array{string, Closure(array<string, mixed>): array<string, mixed>}> */
    private array $configFilters = [];

    /** @var list<array{string, Closure(array<string, mixed>, bool): array<string, mixed>}> */
    private array $pageFilters = [];

    /** @var list<array{string, ProfileDecorator}> */
    private array $decorators = [];

    /** @var list<array{string, Closure(int, int, bool): int}> */
    private array $limitFilters = [];

    /** @var list<array{string, Closure(int|null): (string|null)}> */
    private array $gifChecks = [];

    /** @var array<string, PersonalDataHandler> By extension id. */
    private array $personalData = [];

    /** @var list<AdminScreen> */
    private array $screens = [];

    /** @var array<string, Closure(): mixed> By extension id; each should return a list of ExportSource or ExportFiles. */
    private array $exportSources = [];

    /** @var Closure(string): void */
    private Closure $report;

    /**
     * @param Closure(string): void $report   Receives a line about a failed callback (the server's error log).
     * @param JobRegistry|null      $jobTypes The queue's job types, which receive the extensions' job types; null
     *                                        where no queue runs them.
     */
    public function __construct(Closure $report, private ?JobRegistry $jobTypes = null)
    {
        $this->report = $report;
    }

    /**
     * Adds a listener (ExtensionHooks::on()).
     *
     * @param string                       $extension The extension id.
     * @param string                       $type      A DomainEvent type, or `*` for every type.
     * @param Closure(DomainEvent): void   $listener
     */
    public function addListener(string $extension, string $type, Closure $listener): void
    {
        $this->listeners[$type][] = [$extension, $listener];
    }

    /**
     * Whether some extension listens to events of this type: when none does, the core does not even build them.
     */
    public function hasListeners(string $type): bool
    {
        return isset($this->listeners[$type]) || isset($this->listeners['*']);
    }

    /**
     * Gives the event to each listener of its type, once, in the order they were added.
     */
    public function deliver(DomainEvent $event): void
    {
        foreach (array_merge($this->listeners[$event->type] ?? [], $this->listeners['*'] ?? []) as $listener) {
            [$extension, $callback] = $listener;
            $this->guard($extension, 'listener of ' . $event->type, static function () use ($callback, $event): void {
                $callback($event);
            }, null);
        }
    }

    /**
     * @param Closure(): list<Controller> $controllers
     */
    public function addPublicRoutes(string $extension, Closure $controllers): void
    {
        $this->publicRoutes[] = [$extension, $controllers];
    }

    /**
     * The public controllers of the extensions, built now (when the REST API starts).
     *
     * @return list<Controller>
     */
    public function publicControllers(): array
    {
        $controllers = [];
        foreach ($this->publicRoutes as [$extension, $build]) {
            array_push($controllers, ...$this->guard($extension, 'public routes', $build, []));
        }

        return $controllers;
    }

    /**
     * @param Closure(): list<AdminController> $controllers
     */
    public function addAdminRoutes(string $extension, Closure $controllers): void
    {
        $this->adminRoutes[] = [$extension, $controllers];
    }

    /**
     * The admin controllers of the extensions, built now (when the REST API starts).
     *
     * @return list<AdminController>
     */
    public function adminControllers(): array
    {
        $controllers = [];
        foreach ($this->adminRoutes as [$extension, $build]) {
            array_push($controllers, ...$this->guard($extension, 'admin routes', $build, []));
        }

        return $controllers;
    }

    /**
     * Adds a job type, to the queue's job types too.
     *
     * @throws InvalidArgumentException When the type is malformed or already taken (JobRegistry::register()).
     */
    public function addJob(ExtensionJob $job): void
    {
        $this->jobTypes?->register($job->type, $job->handler, $job->maxAttempts);
        $this->jobs[] = $job;
    }

    /**
     * The job types of the extensions.
     *
     * @return list<ExtensionJob>
     */
    public function jobs(): array
    {
        return $this->jobs;
    }

    /**
     * @param Closure(array<string, mixed>): array<string, mixed> $filter
     */
    public function addConfigFilter(string $extension, Closure $filter): void
    {
        $this->configFilters[] = [$extension, $filter];
    }

    /**
     * The `/config` body after the extensions' filters, before `configVersion` is computed from it, so the version
     * moves with what they add.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function filterConfig(array $body): array
    {
        foreach ($this->configFilters as [$extension, $filter]) {
            $body = $this->guard($extension, 'config filter', static fn (): array => $filter($body), $body);
        }

        return $body;
    }

    /**
     * @param Closure(array<string, mixed>, bool): array<string, mixed> $filter
     */
    public function addPageConfigFilter(string $extension, Closure $filter): void
    {
        $this->pageFilters[] = [$extension, $filter];
    }

    /**
     * `window.QUELORA_CONFIG` after the extensions' filters.
     *
     * @param array<string, mixed> $config
     * @param bool                 $cloud  Whether the site is in cloud mode.
     * @return array<string, mixed>
     */
    public function filterPageConfig(array $config, bool $cloud): array
    {
        foreach ($this->pageFilters as [$extension, $filter]) {
            $config = $this->guard(
                $extension,
                'page configuration filter',
                static fn (): array => $filter($config, $cloud),
                $config
            );
        }

        return $config;
    }

    public function addDecorator(string $extension, ProfileDecorator $decorator): void
    {
        $this->decorators[] = [$extension, $decorator];
    }

    /**
     * Whether some extension decorates profile objects.
     */
    public function decorates(): bool
    {
        return [] !== $this->decorators;
    }

    /**
     * The fields every decorator sets on these profiles, merged in the order the decorators were added.
     *
     * @param list<string> $profileIds Distinct profile ids, at least one.
     * @return array<string, array<string, mixed>>
     */
    public function decorations(array $profileIds): array
    {
        $fields = [];
        foreach ($this->decorators as [$extension, $decorator]) {
            $added = $this->guard($extension, 'profile decorator', static fn (): array => $decorator->decorate(
                $profileIds
            ), []);
            foreach ($added as $profileId => $values) {
                // PHP turns a key of digits only into an integer.
                $profileId = (string) $profileId;
                $fields[$profileId] = array_replace($fields[$profileId] ?? [], $values);
            }
        }

        return $fields;
    }

    /**
     * @param Closure(int, int, bool): int $filter
     */
    public function addCommentLimitFilter(string $extension, Closure $filter): void
    {
        $this->limitFilters[] = [$extension, $filter];
    }

    /**
     * The length limit of a member's new comment, reply or edit after the extensions' filters (specs/gamification.md
     * §9.2). A filter's answer below 1 is ignored.
     *
     * @param int  $limit   The post's limit.
     * @param int  $userId  The writer's WordPress user id.
     * @param bool $isReply A reply rather than a top-level comment.
     */
    public function commentLimit(int $limit, int $userId, bool $isReply): int
    {
        foreach ($this->limitFilters as [$extension, $filter]) {
            $filtered = $this->guard(
                $extension,
                'comment limit filter',
                static fn (): int => $filter($limit, $userId, $isReply),
                $limit
            );
            $limit = $filtered >= 1 ? $filtered : $limit;
        }

        return $limit;
    }

    /**
     * @param Closure(int|null): (string|null) $check
     */
    public function addGifCheck(string $extension, Closure $check): void
    {
        $this->gifChecks[] = [$extension, $check];
    }

    /**
     * Whether some extension decides who may use GIFs.
     */
    public function checksGifs(): bool
    {
        return [] !== $this->gifChecks;
    }

    /**
     * Why this user may not search or post GIFs, or null when they may (specs/gamification.md §9.4). A check that
     * fails lets the user through: the site's own GIF switch still applies.
     *
     * @param int|null $userId The WordPress user id; null for a visitor without a session.
     */
    public function gifRefusal(?int $userId): ?string
    {
        foreach ($this->gifChecks as [$extension, $check]) {
            $refusal = $this->guard($extension, 'GIF check', static fn (): ?string => $check($userId), null);
            if (is_string($refusal) && '' !== $refusal) {
                return $refusal;
            }
        }

        return null;
    }

    public function addPersonalData(string $extension, PersonalDataHandler $handler): void
    {
        $this->personalData[$extension] = $handler;
    }

    /**
     * The extensions' parts of personal data, by extension id.
     *
     * @return array<string, PersonalDataHandler>
     */
    public function personalData(): array
    {
        return $this->personalData;
    }

    /**
     * @param Closure(): mixed $sources Returns the extension's list of ExportSource and ExportFiles.
     */
    public function addExportSources(string $extension, Closure $sources): void
    {
        $this->exportSources[$extension] = $sources;
    }

    /**
     * The collections each extension adds to a migration package (stage 5.6), by extension id: only the sources it
     * returns, none when its callback fails. The export lists them after the core's and warns about an enabled
     * extension that adds none.
     *
     * @return array<string, list<ExportSource|ExportFiles>>
     */
    public function exportSources(): array
    {
        $sources = [];
        foreach ($this->exportSources as $extension => $callback) {
            // An extension may break its contract: keep only what is a source.
            $found = $this->guard($extension, 'export sources', $callback, []);
            $sources[$extension] = array_values(array_filter(
                is_array($found) ? $found : [],
                static fn (mixed $source): bool => $source instanceof ExportSource || $source instanceof ExportFiles
            ));
        }

        return $sources;
    }

    /**
     * @throws InvalidArgumentException When another extension took the slug.
     */
    public function addScreen(AdminScreen $screen): void
    {
        foreach ($this->screens as $taken) {
            if ($taken->slug === $screen->slug) {
                throw new InvalidArgumentException('A screen slug is used once.');
            }
        }
        $this->screens[] = $screen;
    }

    /**
     * The admin app sections of the extensions.
     *
     * @return list<AdminScreen>
     */
    public function screens(): array
    {
        return $this->screens;
    }

    /**
     * Runs an extension's callback; a failure is reported and gives the fallback.
     *
     * @template T
     * @param string     $extension The extension id, for the report.
     * @param string     $point     What was called, for the report.
     * @param Closure(): T $work
     * @param T          $fallback
     * @return T
     */
    public function guard(string $extension, string $point, Closure $work, mixed $fallback): mixed
    {
        try {
            return $work();
        } catch (Throwable $failure) {
            // The class and place only: exception messages may quote member data.
            ($this->report)(sprintf(
                'Quelora Comments: extension %1$s, %2$s failed: %3$s at %4$s:%5$d',
                $extension,
                $point,
                get_class($failure),
                $failure->getFile(),
                $failure->getLine()
            ));

            return $fallback;
        }
    }
}
