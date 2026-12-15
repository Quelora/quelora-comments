<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Sync;

use Closure;
use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * The pause of the cloud sync jobs (specs/cloud-mode.md §6.4): when the cloud refuses the site's credentials
 * (`quelora_cloud_auth`: a revoked, expired or unknown key, a missing scope, or no saved connection), every cloud job
 * waits instead of spending its attempts, and the Cloud tab says why. Connecting again (a new key) or a connection
 * test whose `whoami` step passes lifts the pause.
 *
 * Stored in `quelora_comments_cloud_sync_paused` as `{"at", "code", "cloudCode"}`: the failure's status code and the
 * cloud's `site_key_*` code, nothing else.
 */
final class CloudSyncPause
{
    /** @var Closure(): int */
    private Closure $clock;

    /**
     * @param OptionStore    $options The site's options.
     * @param Closure(): int $clock   Current Unix time in seconds.
     */
    public function __construct(private OptionStore $options, Closure $clock)
    {
        $this->clock = $clock;
    }

    /**
     * Pauses the cloud jobs because of this failure.
     */
    public function record(CloudFailure $failure): void
    {
        $this->options->set(OptionNames::CLOUD_SYNC_PAUSED, [
            'at' => ($this->clock)(),
            'code' => $failure->errorCode,
            'cloudCode' => $failure->cloudCode,
        ], false);
    }

    /**
     * Lets the cloud jobs run again.
     */
    public function clear(): void
    {
        if ($this->isPaused()) {
            $this->options->delete(OptionNames::CLOUD_SYNC_PAUSED);
        }
    }

    /**
     * Whether the cloud jobs are paused.
     */
    public function isPaused(): bool
    {
        return null !== $this->current();
    }

    /**
     * Why the cloud jobs are paused, or null when they run.
     *
     * @return array{at: int, code: string, cloudCode: string|null}|null
     */
    public function current(): ?array
    {
        $stored = $this->options->get(OptionNames::CLOUD_SYNC_PAUSED);
        if (!is_array($stored) || !is_string($stored['code'] ?? null)) {
            return null;
        }

        return [
            'at' => is_int($stored['at'] ?? null) ? $stored['at'] : 0,
            'code' => $stored['code'],
            'cloudCode' => is_string($stored['cloudCode'] ?? null) ? $stored['cloudCode'] : null,
        ];
    }
}
