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
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\JobRegistry;

/**
 * What an enabled extension can plug into the core (specs/gamification.md §11.1), given to Extension::register()
 * once per request. Nothing registered here exists while the extension is off.
 *
 * 1. The registry itself (ExtensionRegistry, ExtensionSwitch) is the first point; the others are here:
 * 2. on(): domain events, after the commit of the write that caused them.
 * 3. publicRoutes(), adminRoutes(): controllers under `quelora/v1` and `quelora/v1/admin`.
 * 4. job(): job types of the queue, recurring or queued on demand, on the jobs screen.
 * 5. filterConfig(), filterPageConfig(): the `/config` body (for example a `plugins.ui` entry; `configVersion`
 *    follows) and the page's `QUELORA_CONFIG` (for example `assetBaseUrl`).
 * 6. decorateProfiles(): fields of the profile objects, after the thread and profile caches.
 * 7. filterCommentLimit(), checkGifs(): the comment pipeline's length limit for a member and the GIF permission.
 * 8. personalData(): export, erasure and account deletion.
 * 9. adminScreen(): a section of the admin app.
 *
 * And, since stage 5.6, exportSources(): the extension's collections in a migration package to Quelora Cloud.
 */
final class ExtensionHooks
{
    /**
     * @param ExtensionPoints $points    Where the registrations go.
     * @param string          $extension The registering extension's id.
     */
    public function __construct(private ExtensionPoints $points, private string $extension)
    {
    }

    /**
     * The registering extension's id.
     */
    public function extension(): string
    {
        return $this->extension;
    }

    /**
     * Listens to one type of domain event, or to all of them with `*`. The listener runs once per event, after the
     * commit of the write (never for a write that rolled back), inside the member's request: keep it short (one
     * insert, say) and leave the work to a job. What it throws is logged and does not reach the member.
     *
     * @param string                     $type     A DomainEvent type, or `*`.
     * @param Closure(DomainEvent): void $listener
     * @throws InvalidArgumentException When the type is unknown.
     */
    public function on(string $type, Closure $listener): void
    {
        if ('*' !== $type && !in_array($type, DomainEvent::TYPES, true)) {
            throw new InvalidArgumentException('Unknown domain event type.');
        }
        $this->points->addListener($this->extension, $type, $listener);
    }

    /**
     * Public API controllers (`/wp-json/quelora/v1/...`), with the request pipeline of the core's (client header,
     * rate limits, token, captcha, caching headers). Built when the REST API starts.
     *
     * @param Closure(): list<Controller> $controllers
     */
    public function publicRoutes(Closure $controllers): void
    {
        $this->points->addPublicRoutes($this->extension, $controllers);
    }

    /**
     * Admin API controllers (`/wp-json/quelora/v1/admin/...`), behind the capability and nonce checks and the cloud
     * policy of each route (a route without one is refused in cloud mode). Built when the REST API starts.
     *
     * @param Closure(): list<AdminController> $controllers
     */
    public function adminRoutes(Closure $controllers): void
    {
        $this->points->addAdminRoutes($this->extension, $controllers);
    }

    /**
     * A job type of the queue. With a recurrence (ExtensionJob::EVERY_MINUTE, HOURLY, DAILY), a WP-Cron event
     * queues it at that pace and the jobs screen can switch it off; without one, the extension queues it itself
     * (JobQueue) and the screen lists it read-only.
     *
     * @param string      $type        1 to 64 lowercase letters, digits, `.`, `_` or `-`, unique in the plugin.
     * @param string|null $recurrence  ExtensionJob::EVERY_MINUTE, HOURLY or DAILY; null for a job queued on demand.
     * @param (Closure(): bool)|null $due For a recurring job: whether there is work, checked before each run is
     *                                    queued (one cheap read); null queues it at every recurrence.
     */
    public function job(
        string $type,
        JobHandler $handler,
        int $maxAttempts = JobRegistry::DEFAULT_MAX_ATTEMPTS,
        ?string $recurrence = null,
        ?Closure $due = null
    ): void {
        $this->points->addJob(new ExtensionJob($type, $handler, $maxAttempts, $recurrence, $due));
    }

    /**
     * Changes the `/config` body before its `configVersion` is computed: the widget then drops a cached copy as soon
     * as the filter's output changes. The body is the same for every visitor and is cached by browsers and proxies:
     * no user data.
     *
     * @param Closure(array<string, mixed>): array<string, mixed> $filter
     */
    public function filterConfig(Closure $filter): void
    {
        $this->points->addConfigFilter($this->extension, $filter);
    }

    /**
     * Changes the page's `window.QUELORA_CONFIG` (specs/widget-integration.md §5.3): the same for every visitor (no
     * user data, no nonce), in local and cloud mode (the second argument says which).
     *
     * @param Closure(array<string, mixed>, bool): array<string, mixed> $filter
     */
    public function filterPageConfig(Closure $filter): void
    {
        $this->points->addPageConfigFilter($this->extension, $filter);
    }

    /**
     * Adds fields to the profile objects of comments and profiles, on every response, after the caches.
     */
    public function decorateProfiles(ProfileDecorator $decorator): void
    {
        $this->points->addDecorator($this->extension, $decorator);
    }

    /**
     * Changes the length limit of a member's new comment, reply or edit: called with the post's limit, the writer's
     * WordPress user id and whether it is a reply; answers the limit to apply (1 or more).
     *
     * @param Closure(int, int, bool): int $filter
     */
    public function filterCommentLimit(Closure $filter): void
    {
        $this->points->addCommentLimitFilter($this->extension, $filter);
    }

    /**
     * Decides who may use GIFs, on top of the site's GIF switch: called with the WordPress user id (null for a
     * visitor without a session); answers null to allow, or the refusal's message. A refused user gets `403
     * {"message": "<text>"}` from the GIF search and trending routes, and the same answer for a comment, reply or
     * edit that holds a GIF. While a check is registered those routes read the session token when one is sent.
     *
     * @param Closure(int|null): (string|null) $check
     */
    public function checkGifs(Closure $check): void
    {
        $this->points->addGifCheck($this->extension, $check);
    }

    /**
     * The extension's part of members' personal data: exported, erased by the personal data eraser and when an
     * account is deleted.
     */
    public function personalData(PersonalDataHandler $handler): void
    {
        $this->points->addPersonalData($this->extension, $handler);
    }

    /**
     * The collections the extension adds to the migration package of an export to Quelora Cloud (stage 5.6,
     * specs/migration-format.md; gamification: task 7.9, specs/gamification.md §10.2): each source names its
     * collection, counts it and reads it in batches of Extended JSON documents; an ExportFiles adds a folder of files
     * instead (images, for example). Called when an export starts and at each of its steps. While an enabled
     * extension adds none, the package's manifest says its data is not included.
     *
     * @param Closure(): list<ExportSource|ExportFiles> $sources
     */
    public function exportSources(Closure $sources): void
    {
        $this->points->addExportSources($this->extension, $sources);
    }

    /**
     * A section of the admin app.
     */
    public function adminScreen(AdminScreen $screen): void
    {
        $this->points->addScreen($screen);
    }
}
