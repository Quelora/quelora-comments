<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles;

use Closure;

/**
 * Decides whether the WordPress avatar may replace a profile's stored picture (`ensureProfileExists`,
 * specs/data-model.md §4.4).
 *
 * A picture the member chose in the widget (a `data:image/…;base64,` URI, or a file uploaded through the plugin and
 * therefore under the site's uploads URL, which replaces the cloud's own `BASE_URL`) is never overwritten; any other
 * stored value follows the account's avatar.
 */
final class PicturePolicy
{
    /** @var Closure(): string */
    private Closure $localBaseUrl;

    /**
     * @param Closure(): string $localBaseUrl The uploads base URL (`wp_get_upload_dir()['baseurl']`), read only
     *                                        when needed.
     */
    public function __construct(Closure $localBaseUrl)
    {
        $this->localBaseUrl = $localBaseUrl;
    }

    /**
     * The picture to store, given the stored one and the account's avatar.
     */
    public function resolve(?string $stored, ?string $avatar): ?string
    {
        return $this->isCustom($stored) ? $stored : $avatar;
    }

    /**
     * Whether the stored picture was chosen in the widget.
     */
    private function isCustom(?string $stored): bool
    {
        if (null === $stored) {
            return false;
        }
        if (1 === preg_match('/^data:image\/[a-z]+;base64,/', $stored)) {
            return true;
        }
        // An empty base would match every URL (JavaScript's startsWith('') is true); never treat that as local.
        $base = ($this->localBaseUrl)();

        return '' !== $base && str_starts_with($stored, $base);
    }
}
