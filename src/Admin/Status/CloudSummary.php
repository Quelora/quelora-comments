<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Status;

use Quelora\Comments\Cloud\CloudServices;
use Quelora\Comments\Cloud\Sync\CloudSyncStatus;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;

/**
 * What the status screen's "Mode" table shows (task 5.9, specs/cloud-mode.md §2): the mode, the saved connection's
 * addresses, the last call to the cloud and the cloud sync jobs. Read from the options and the job table only: no
 * secret is decrypted and nothing is called.
 *
 * @immutable
 */
final class CloudSummary
{
    /**
     * @param string                    $mode            `local`, `migrating` or `cloud`.
     * @param bool                      $connected       Whether a connection is saved.
     * @param string|null               $dashboardApiUrl The cloud's dashboard API (the admin adapter and the sync).
     * @param string|null               $publicApiUrl    The cloud's public API (the widget in cloud mode).
     * @param array<string, mixed>|null $lastCall        `{at, route, status, latencyMs, error}` of the last call.
     * @param array<string, mixed>|null $sync            The cloud sync jobs (CloudSyncStatus::describe()); null when
     *                                                   they cannot be read.
     */
    public function __construct(
        public string $mode,
        public bool $connected,
        public ?string $dashboardApiUrl,
        public ?string $publicApiUrl,
        public ?array $lastCall,
        public ?array $sync
    ) {
    }

    /**
     * The summary of the site.
     */
    public static function read(CloudServices $cloud, CloudSyncStatus $sync, OptionStore $options): self
    {
        $store = $cloud->store();
        $connected = $store->isConnected();
        $dashboard = $cloud->dev()->dashboardApiUrl() ?? $options->get(OptionNames::CLOUD_DASHBOARD_API_URL);
        $public = $store->publicApiUrl();
        $lastCall = $connected ? ($cloud->status()->read()['lastCall'] ?? null) : null;
        try {
            $jobs = $sync->describe();
        } catch (DatabaseError) {
            $jobs = null;
        }

        return new self(
            $cloud->mode()->current(),
            $connected,
            $connected && is_string($dashboard) && '' !== $dashboard ? $dashboard : null,
            $connected && '' !== $public ? $public : null,
            is_array($lastCall) ? $lastCall : null,
            $jobs
        );
    }
}
