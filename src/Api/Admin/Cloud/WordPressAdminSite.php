<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Cloud;

use Quelora\Comments\Cloud\Admin\AdminSite;
use Quelora\Comments\Cloud\CloudConfigVersion;
use Quelora\Comments\Domain\Identity\WordPressAuthUrls;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Settings\SetupState;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\SiteDescription;

/**
 * WordPress's side of the cloud adapter's settings routes (AdminSite).
 */
final class WordPressAdminSite implements AdminSite
{
    /**
     * @param SiteDescription   $description The local description rule.
     * @param SetupState        $setup       The setup wizard's flag.
     * @param WordPressAuthUrls  $urls        The login, logout and registration screens.
     * @param CloudConfigVersion $version     The widget's configuration version in cloud mode.
     * @param SiteSettingsStore  $settings    The local site settings, which keep the `thread` module.
     */
    public function __construct(
        private SiteDescription $description,
        private SetupState $setup,
        private WordPressAuthUrls $urls,
        private CloudConfigVersion $version,
        private SiteSettingsStore $settings
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function siteUrl(): string
    {
        return home_url();
    }

    /**
     * {@inheritDoc}
     */
    public function loginUrls(): array
    {
        return [
            'loginUrl' => $this->urls->login(),
            'logoutUrl' => $this->urls->logout(),
            'registrationUrl' => $this->urls->registration() ?? '',
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function canManageSettings(): bool
    {
        return current_user_can(AdminCapability::SETTINGS);
    }

    /**
     * {@inheritDoc}
     */
    public function description(mixed $description): string
    {
        return $this->description->check($description);
    }

    /**
     * {@inheritDoc}
     */
    public function text(string $text): string
    {
        return sanitize_text_field($text);
    }

    /**
     * {@inheritDoc}
     */
    public function completeSetup(): void
    {
        $this->setup->complete();
    }

    /**
     * {@inheritDoc}
     */
    public function cloudSettingsSaved(): void
    {
        $this->version->bump();
    }

    /**
     * {@inheritDoc}
     */
    public function thread(): array
    {
        return $this->settings->load()->thread()->module();
    }

    /**
     * {@inheritDoc}
     */
    public function saveThread(array $module): void
    {
        $this->settings->saveThread($module);
    }
}
