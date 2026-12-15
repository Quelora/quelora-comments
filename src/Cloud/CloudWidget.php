<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud;

use Quelora\Comments\Cloud\Connection\CloudConnectionStore;
use Quelora\Comments\Cloud\Http\CloudStatus;

/**
 * What the page configuration needs in cloud mode (specs/cloud-mode.md §5.1): the cloud public API the widget talks
 * to, the `configVersion` that makes the widget drop a configuration it cached in the other mode, and the enterprise
 * modules the cloud reported for the tenant. Reads options only (all autoloaded): a page view never calls the cloud
 * and never decrypts a secret.
 */
final class CloudWidget
{
    /**
     * @param CloudMode            $mode          The site's mode.
     * @param CloudConnectionStore $store         The saved connection.
     * @param CloudConfigVersion   $version       Changed at each switch and cloud settings save.
     * @param string               $pluginVersion The plugin version, the first part of `configVersion`.
     * @param CloudStatus|null     $status        What the cloud last reported (its capabilities).
     */
    public function __construct(
        private CloudMode $mode,
        private CloudConnectionStore $store,
        private CloudConfigVersion $version,
        private string $pluginVersion,
        private ?CloudStatus $status = null
    ) {
    }

    /**
     * Whether the cloud reported this enterprise module for the tenant (CloudStatus::offersModule()).
     */
    public function offersModule(string $module): bool
    {
        return null !== $this->status && $this->status->offersModule($module);
    }

    /**
     * The cloud public API base URL when the widget talks to the cloud: in cloud mode, with a saved connection that
     * knows the URL. Null otherwise, and the widget keeps talking to the site.
     */
    public function apiUrl(): ?string
    {
        if (CloudMode::CLOUD !== $this->mode->current()) {
            return null;
        }
        $url = $this->store->publicApiUrl();

        return '' === $url ? null : $url;
    }

    /**
     * The widget's `configVersion` in cloud mode: the plugin version and the value of the last switch or save.
     */
    public function configVersion(): string
    {
        return $this->pluginVersion . '-cloud-' . $this->version->current();
    }
}
