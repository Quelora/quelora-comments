<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Posts;

use Quelora\Comments\Infrastructure\Database\HookGuard;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * Decides when the posts backfill (PostBackfillJob, decision D73) is queued: on activation, after the schema or the
 * plugin is upgraded (posts published while an older version ran have no row), and when the enabled post types gain
 * a type (its published posts have none either).
 *
 * Every method is a WordPress callback: a database failure is reported through the guard and never breaks the
 * activation, the page load or the settings save that triggered it. A missed backfill only means that writes fall
 * back to the entity lookup until the next trigger.
 */
final class PostBackfill
{
    /**
     * @param JobQueue         $queue   Receives the job.
     * @param EnabledPostTypes $types   Resolves the old and new values of the post types option.
     * @param OptionStore      $options Holds the plugin version the last upgrade check saw.
     * @param string           $version The running plugin version.
     * @param HookGuard        $guard   Reports failures instead of throwing them.
     */
    public function __construct(
        private JobQueue $queue,
        private EnabledPostTypes $types,
        private OptionStore $options,
        private string $version,
        private HookGuard $guard
    ) {
    }

    /**
     * Queues a backfill from the first post, unless one is already waiting or running (activation, schema upgrade).
     */
    public function start(): void
    {
        $this->guard->run(
            PostBackfillJob::TYPE,
            fn () => $this->queue->enqueueOnce(PostBackfillJob::TYPE, PostBackfillJob::payload())
        );
    }

    /**
     * Queues a backfill once per plugin version (`plugins_loaded`, once the schema is current). Reads one autoloaded
     * option on every request and writes it only when the version changed.
     */
    public function afterUpgrade(): void
    {
        if ($this->version === $this->options->get(OptionNames::PLUGIN_VERSION) || $this->guard->otherSite()) {
            return;
        }
        $this->guard->run(PostBackfillJob::TYPE, function (): void {
            $this->queue->enqueueOnce(PostBackfillJob::TYPE, PostBackfillJob::payload());
            $this->options->set(OptionNames::PLUGIN_VERSION, $this->version, true);
        });
    }

    /**
     * `update_option_quelora_comments_post_types`.
     *
     * @param mixed $old The previous value.
     * @param mixed $new The saved value.
     */
    public function onPostTypesUpdated(mixed $old, mixed $new): void
    {
        $this->typesChanged($old, $new);
    }

    /**
     * `add_option_quelora_comments_post_types`: the first choice replaces the defaults.
     *
     * @param mixed $option The option name.
     * @param mixed $value  The saved value.
     */
    public function onPostTypesAdded(mixed $option, mixed $value): void
    {
        $this->typesChanged(null, $value);
    }

    /**
     * Queues a backfill from the first post when a type was enabled. A new job is queued even when one is open: a
     * running backfill may already be past the new type's oldest posts. Two backfills at once only repeat lookups.
     */
    private function typesChanged(mixed $old, mixed $new): void
    {
        if ($this->guard->otherSite() || [] === array_diff($this->types->resolve($new), $this->types->resolve($old))) {
            return;
        }
        $this->guard->run(
            PostBackfillJob::TYPE,
            fn () => $this->queue->enqueue(PostBackfillJob::TYPE, PostBackfillJob::payload())
        );
    }
}
