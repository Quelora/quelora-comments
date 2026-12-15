<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Sync;

use Closure;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Http\CloudClient;
use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Legal\CloudTerms;
use Quelora\Comments\Cloud\Legal\CloudTermsRequired;
use Quelora\Comments\Infrastructure\Jobs\RetryLater;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are codes, never output.

/**
 * What every cloud sync job does around its calls (specs/cloud-mode.md §6.4):
 *
 * - outside cloud mode it calls nothing: no request leaves a site in local mode (§1.2), and a job queued before a
 *   switch back to local mode ends without effect;
 * - a job that sends site data (`sends`: posts, their trash state, user accounts, the backfill) calls nothing while
 *   the cloud's current terms are not accepted (CloudTerms, decision D149): the runner holds those jobs then
 *   (CloudSyncJobs::SENDING, Plugin::registerCloudJobs()), and one run anyway fails with CloudTermsRequired, wrapped
 *   in RetryLater so it waits an hour and is not dropped. The erasure of a deleted account and the SEO read send no
 *   new site data and keep running;
 * - a refused credential (`quelora_cloud_auth`, or no saved connection) pauses every cloud job (CloudSyncPause) and
 *   fails this attempt;
 * - a suspended tenant (`quelora_cloud_suspended`, decision D150) is recorded (CloudStatus): the runner then holds the
 *   sending jobs as it does without the terms (Plugin::registerCloudJobs()), and this run waits an hour (RetryLater),
 *   so nothing is lost. Calls the cloud answered here are to routes it refuses a suspended tenant, so an answer records
 *   the tenant as active again, and the held jobs run at the queue's next turn;
 * - a read-only tenant (decision D154) holds nothing: the cloud serves it the sync routes and the public thread. An
 *   answer here does not clear that status (CloudStatus::recordServed()): it says the tenant is not suspended, not
 *   that its plan came back. A `quelora_cloud_read_only` refusal, which these routes do not send, is recorded and
 *   left to the queue's backoff;
 * - an answer with `Retry-After` (a 429) makes the queue wait at least that long (RetryLater);
 * - any other failure is the queue's to retry with its backoff.
 */
final class CloudSyncGate
{
    /** How long a sending job run without the accepted terms waits before its next attempt. */
    public const TERMS_WAIT_MS = 3_600_000;

    /** How long a job refused because the tenant is suspended waits before its next attempt. */
    public const SUSPENDED_WAIT_MS = 3_600_000;

    /** @var Closure(): ?CloudClient */
    private Closure $client;

    /**
     * @param CloudMode               $mode   The site's mode.
     * @param Closure(): ?CloudClient $client The client of the saved connection; null when none is saved.
     * @param CloudSyncPause          $pause  Pauses the cloud jobs.
     * @param CloudTerms              $terms  The acceptance of the cloud's terms (D149).
     */
    public function __construct(
        private CloudMode $mode,
        Closure $client,
        private CloudSyncPause $pause,
        private CloudTerms $terms
    ) {
        $this->client = $client;
    }

    /**
     * Whether the cloud jobs may call the cloud (the site is in cloud mode).
     */
    public function open(): bool
    {
        return CloudMode::CLOUD === $this->mode->current();
    }

    /**
     * Runs the calls in cloud mode; does nothing in another mode.
     *
     * @param Closure(CloudSyncApi): void $calls
     * @param bool                        $sends Whether the calls send site data (needs the accepted terms); false
     *                                           for the erasure and the reads.
     * @throws CloudFailure When the cloud did not accept a call.
     * @throws RetryLater   When it asked to wait, the terms are not accepted (`sends`), or the tenant is suspended.
     */
    public function run(Closure $calls, bool $sends = true): void
    {
        if (!$this->open()) {
            return;
        }
        if ($sends && !$this->terms->current()) {
            throw new RetryLater(self::TERMS_WAIT_MS, new CloudTermsRequired());
        }
        $client = ($this->client)();
        try {
            if (null === $client) {
                throw new CloudFailure(CloudFailure::AUTH, 'not_connected');
            }
            $answered = $client->answered();
            try {
                $calls(new CloudSyncApi($client));
            } finally {
                if ($client->answered() > $answered) {
                    $client->recordServed();
                }
            }
        } catch (CloudFailure $failure) {
            if (CloudFailure::AUTH === $failure->kind) {
                $this->pause->record($failure);
            }
            if (CloudFailure::SUSPENDED === $failure->kind) {
                // The dashboard API's refusals are recorded by the client; the public API's (the SEO read) here.
                $client?->recordTenant(CloudStatus::TENANT_SUSPENDED);

                throw new RetryLater(self::SUSPENDED_WAIT_MS, $failure);
            }
            if (CloudFailure::READ_ONLY === $failure->kind) {
                $client?->recordTenant(CloudStatus::TENANT_READ_ONLY);
            }
            if (null !== $failure->retryAfter) {
                throw new RetryLater($failure->retryAfter * 1000, $failure);
            }
            throw $failure;
        }
    }
}
