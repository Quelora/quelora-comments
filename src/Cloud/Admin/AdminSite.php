<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Admin;

use Quelora\Comments\Infrastructure\Settings\InvalidSettings;

/**
 * What the cloud adapter's settings routes need from WordPress: the site's URLs, the current user's right to see the
 * settings, the local description rule, text sanitizing, the setup flag, the widget's configuration version and the
 * site's own thread display setting. Kept
 * behind this interface so the adapter runs without WordPress in unit tests and against the development cloud.
 */
interface AdminSite
{
    /**
     * The site's URL (`home_url()`).
     */
    public function siteUrl(): string;

    /**
     * The WordPress screens the cloud widget links to in external-session mode (specs/cloud-mode.md §3.4 item 4):
     * `loginUrl`, `logoutUrl` and `registrationUrl` (`""` while registration is closed).
     *
     * @return array{loginUrl: string, logoutUrl: string, registrationUrl: string}
     */
    public function loginUrls(): array;

    /**
     * Whether the current user may see and change the settings (`manage_options`).
     */
    public function canManageSettings(): bool;

    /**
     * The description a request sends, as the local S2 would save it (SiteDescription::check()).
     *
     * @throws InvalidSettings With the local message.
     */
    public function description(mixed $description): string;

    /**
     * Text as the local S3 stores it (`sanitize_text_field()`).
     */
    public function text(string $text): string;

    /**
     * Records that the setup wizard was completed (SetupState).
     */
    public function completeSetup(): void;

    /**
     * Called after the cloud accepted a save of the client's settings (S2, S3, and the login and CORS values of the
     * connect step and the mode switch): the widget's cached configuration is out of date (CloudConfigVersion).
     */
    public function cloudSettingsSaved(): void;

    /**
     * The site's `thread` module (decision D146), kept in the local settings in both modes: it is the site's own
     * display preference and the cloud's `config` has no such module.
     *
     * @return array{display: string}
     */
    public function thread(): array;

    /**
     * Saves the `thread` module in the local settings.
     *
     * @param array<mixed> $module The module sent by the settings screens.
     * @throws InvalidSettings With the module's message; nothing is saved.
     */
    public function saveThread(array $module): void;
}
