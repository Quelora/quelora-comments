<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin;

use Quelora\Comments\Admin\App\AdminPage;
use Quelora\Comments\Admin\App\AdminTabs;

/**
 * The plugin's top-level wp-admin menu, "Quelora": one entry per section of the admin app, each shown to the users
 * whose capabilities allow it (decision D47), then the server-rendered Status page for administrators.
 */
final class AdminMenu
{
    /**
     * @param AdminPage  $app    The page hosting the admin app.
     * @param AdminTabs  $tabs   The app's sections.
     * @param StatusPage $status The status page.
     */
    public function __construct(private AdminPage $app, private AdminTabs $tabs, private StatusPage $status)
    {
    }

    /**
     * Adds the menu and its pages (`admin_menu`). The first entry repeats the parent's slug, so the menu's first
     * item reads "Dashboard" rather than "Quelora" twice; the other sections link to the same page with their tab.
     */
    public function addMenu(): void
    {
        $hook = add_menu_page(
            __('Quelora Comments', 'quelora-comments'),
            'Quelora',
            AdminPage::CAPABILITY,
            AdminPage::SLUG,
            [$this->app, 'render'],
            'dashicons-admin-comments'
        );
        foreach ($this->tabs->inMenu() as $tab => [$label, $capability]) {
            $slug = $this->tabs->menuSlug($tab);
            add_submenu_page(
                AdminPage::SLUG,
                __('Quelora Comments', 'quelora-comments'),
                $label,
                $capability,
                $slug,
                AdminPage::SLUG === $slug ? [$this->app, 'render'] : ''
            );
        }
        add_submenu_page(
            AdminPage::SLUG,
            __('Quelora status', 'quelora-comments'),
            __('Status', 'quelora-comments'),
            StatusPage::CAPABILITY,
            StatusPage::SLUG,
            [$this->status, 'render']
        );
        add_action('load-' . $hook, [$this->app, 'load']);
        add_filter('submenu_file', [$this, 'currentEntry'], 10, 2);
    }

    /**
     * Highlights the entry of the section a page load opens (`submenu_file`). The app moves the highlight itself
     * when it switches sections without a reload.
     *
     * @param mixed $submenuFile The entry WordPress would highlight (null: decided by the page).
     * @param mixed $parentFile  The menu the page belongs to.
     */
    public function currentEntry(mixed $submenuFile, mixed $parentFile): mixed
    {
        if (AdminPage::SLUG !== $parentFile) {
            return $submenuFile;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter.
        $tab = isset($_GET['tab']) && is_string($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';

        return isset($this->tabs->inMenu()[$tab]) ? $this->tabs->menuSlug($tab) : $submenuFile;
    }
}
