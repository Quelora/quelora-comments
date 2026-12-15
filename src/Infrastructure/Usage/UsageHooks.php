<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Usage;

use Quelora\Comments\Infrastructure\Database\HookGuard;

/**
 * The hooks of the usage measures (stage 10, specs/usage-capacity.md §3): the request sampler on the REST filters,
 * the reports of calls to outside services (ExternalSpend) and of push batches (stage 9), the buffer's write at the
 * end of the request, and the hourly event.
 */
final class UsageHooks
{
    /** The action stage 9 fires after each batch of Web Push messages: `array{sent, failed, removed}`. */
    public const PUSH_BATCH_ACTION = 'quelora_comments_push_batch_sent';

    /**
     * @param UsageBuffer     $buffer  The request's measures.
     * @param RequestSampler  $sampler The REST sampler.
     * @param UsageRepository $usage   The usage table.
     * @param UsageHourly     $hourly  The hourly event.
     * @param HookGuard       $guard   Reports database failures instead of breaking the request.
     */
    public function __construct(
        private UsageBuffer $buffer,
        private RequestSampler $sampler,
        private UsageRepository $usage,
        private UsageHourly $hourly,
        private HookGuard $guard
    ) {
    }

    /**
     * Registers the hooks.
     */
    public function register(): void
    {
        // First before every other callback filter, last after them, so the measure covers the plugin's own checks.
        add_filter('rest_request_before_callbacks', [$this->sampler, 'before'], PHP_INT_MIN, 3);
        add_filter('rest_request_after_callbacks', [$this->sampler, 'after'], PHP_INT_MAX, 3);
        add_action(ExternalSpend::ACTION, [$this, 'onCall'], 10, 3);
        add_action(self::PUSH_BATCH_ACTION, [$this, 'onPushBatch'], 10, 1);
        add_action('shutdown', [$this, 'flush']);
        add_action('init', [$this->hourly, 'schedule']);
        add_action(UsageHourly::HOOK, [$this->hourly, 'run']);
    }

    /**
     * Schedules the hourly event (activation).
     */
    public function schedule(): void
    {
        $this->hourly->schedule();
    }

    /**
     * Counts calls to an outside service (ExternalSpend::ACTION). Unknown services are ignored.
     */
    public function onCall(mixed $service, mixed $units = 0, mixed $calls = 1): void
    {
        if (!is_string($service) || !in_array($service, ExternalSpend::SERVICES, true)) {
            return;
        }
        $this->buffer->add(new UsageDelta(
            UsageMetric::spend($service),
            events: max(0, is_numeric($calls) ? (int) $calls : 0),
            units: max(0, is_numeric($units) ? (int) $units : 0)
        ));
    }

    /**
     * Counts the messages of a push batch (stage 9): each sent or failed message was a request to a push service.
     * A batch that is not the documented array is ignored.
     */
    public function onPushBatch(mixed $counts = null): void
    {
        if (!is_array($counts)) {
            return;
        }
        $sent = is_numeric($counts['sent'] ?? null) ? max(0, (int) $counts['sent']) : 0;
        $failed = is_numeric($counts['failed'] ?? null) ? max(0, (int) $counts['failed']) : 0;
        if ($sent + $failed > 0) {
            $this->buffer->add(new UsageDelta(UsageMetric::spend(ExternalSpend::PUSH), events: $sent + $failed));
        }
    }

    /**
     * Writes the request's measures (`shutdown`): one statement when the request measured anything, none otherwise.
     */
    public function flush(): void
    {
        if ($this->buffer->isEmpty() || $this->guard->otherSite()) {
            return;
        }
        $this->guard->run('shutdown', fn () => $this->buffer->flush($this->usage));
    }
}
