<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database;

use Closure;

/**
 * Runs the plugin's work inside WordPress actions (a post trashed, a user deleted) without breaking them.
 *
 * WordPress has already done its own work when these actions fire; a storage error of the plugin must not turn the
 * admin's request into a fatal error, so it is reported (without personal data: the messages name tables, indexes
 * and server errors only) and the action goes on.
 *
 * Repositories address the tables of the site that was current when the plugin was loaded. Code that switched to
 * another site of a network (switch_to_blog()) fires the same actions for that site's posts and users; their ids
 * mean nothing in this site's tables, so such calls are skipped.
 */
final class HookGuard
{
    /** @var Closure(string): void */
    private Closure $report;

    /** @var Closure(): bool */
    private Closure $switched;

    /**
     * @param Closure(string): void $report   Receives the message of a failure (error_log in production).
     * @param Closure(): bool       $switched Whether another site is current (ms_is_switched()).
     */
    public function __construct(Closure $report, Closure $switched)
    {
        $this->report = $report;
        $this->switched = $switched;
    }

    /**
     * Whether the current site is not the one the repositories write to.
     */
    public function otherSite(): bool
    {
        return ($this->switched)();
    }

    /**
     * Runs the work, reporting a database failure instead of throwing it.
     *
     * @param string         $hook Action name, for the report.
     * @param Closure(): mixed $work The plugin's reaction to the action.
     */
    public function run(string $hook, Closure $work): void
    {
        try {
            $work();
        } catch (DatabaseError | DuplicateRow $failure) {
            ($this->report)(sprintf('Quelora Comments: %1$s failed: %2$s', $hook, $failure->getMessage()));
        }
    }
}
