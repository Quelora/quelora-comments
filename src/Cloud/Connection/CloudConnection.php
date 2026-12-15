<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Connection;

use Quelora\Comments\Infrastructure\Crypto\Secret;

/**
 * What the site holds to reach Quelora Cloud (specs/cloud-mode.md §4.1): the `cid`, the two base URLs, the site key
 * (none for a connection made with the older `URL:CID:SECRET` string) and the cloud widget secret.
 *
 * The secrets stay Secret objects: a connection put in a response or a log by mistake shows the mask.
 *
 * @immutable
 */
final class CloudConnection
{
    /**
     * @param string       $cid             The site's `cid`.
     * @param string       $dashboardApiUrl The dashboard API base URL, without a trailing slash.
     * @param string       $publicApiUrl    The public API base URL, without a trailing slash; `""` until known.
     * @param SiteKey|null $siteKey         The site key, when the connection has one.
     * @param Secret       $widgetSecret    The cloud widget secret; the absent secret until known.
     */
    public function __construct(
        public string $cid,
        public string $dashboardApiUrl,
        public string $publicApiUrl,
        public ?SiteKey $siteKey,
        public Secret $widgetSecret
    ) {
    }

    /**
     * A copy with another public API URL.
     */
    public function withPublicApiUrl(string $url): self
    {
        return new self($this->cid, $this->dashboardApiUrl, $url, $this->siteKey, $this->widgetSecret);
    }

    /**
     * A copy with another widget secret.
     */
    public function withWidgetSecret(Secret $secret): self
    {
        return new self($this->cid, $this->dashboardApiUrl, $this->publicApiUrl, $this->siteKey, $secret);
    }
}
