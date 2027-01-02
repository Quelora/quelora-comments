<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin;

use Quelora\Comments\Admin\App\AdminPage;

/**
 * The plugin's place in the wp-admin menu: "Quelora", the menu the Quelora plugins share, with the entry "Comments".
 * The sections are the tabs of the admin app, which also links the server-rendered Status page for administrators.
 *
 * Quelora Smart Search adds the same menu with the entry "Search". While both plugins are active it moves the entry of
 * this one into its menu, so the site has one: it relies on the slugs of AdminPage and StatusPage.
 */
final class AdminMenu
{
    /** The entry's label: the name of the product, which is not translated. */
    private const ENTRY = 'Comments';

    /** After WordPress's Settings, as the menu of Quelora Smart Search. */
    private const POSITION = 81;

    /** The Quelora mark in one color (an SVG of fill #a7aaad), which WordPress recolors with the admin's scheme. */
    private const ICON = 'data:image/svg+xml;base64,'
        . 'PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAxMDAgMTAwIj48cGF0aCBmaWxs'
        . 'PSIjYTdhYWFkIiBmaWxsLXJ1bGU9ImV2ZW5vZGQiIGQ9Ik00OCA4YTQwIDQwIDAgMSAwIDAgODBhNDAgNDAgMCAxIDAgMC04'
        . 'MFpNMzAuNiA2NC41TDI2LjUgNzguNUMzMS41IDc3LjYgMzYuMiA3NS42IDQxIDcxQTI0IDI0IDAgMSAwIDMwLjYgNjQuNVoi'
        . 'Lz48cGF0aCBmaWxsPSIjYTdhYWFkIiBkPSJNNDMgNjMuNUM1MCA1Ny41IDYxLjUgNTguNSA2Ny41IDY1LjVDNzQgNzMuNSA4'
        . 'MS41IDgxLjUgOTIgODQuNUM4MiA4OS41IDcxIDg4IDYzLjUgODAuNUM1Ny41IDc0LjUgNTEgNjguNSA0MyA2My41WiIvPjwv'
        . 'c3ZnPg==';

    /**
     * @param AdminPage  $app    The page hosting the admin app.
     * @param StatusPage $status The status page.
     */
    public function __construct(private AdminPage $app, private StatusPage $status)
    {
    }

    /**
     * Adds the menu and its pages (`admin_menu`). The Status page is registered as an entry, which is how WordPress
     * knows the page and who may open it, and leaves the menu before it is printed (tidyEntries()).
     */
    public function addMenu(): void
    {
        $hook = add_menu_page(
            __('Quelora Comments', 'quelora-comments'),
            'Quelora',
            AdminPage::CAPABILITY,
            AdminPage::SLUG,
            [$this->app, 'render'],
            self::ICON,
            self::POSITION
        );
        $this->addEntry();
        add_submenu_page(
            AdminPage::SLUG,
            __('Quelora status', 'quelora-comments'),
            __('Status', 'quelora-comments'),
            StatusPage::CAPABILITY,
            StatusPage::SLUG,
            [$this->status, 'render']
        );
        add_action('load-' . $hook, [$this->app, 'load']);
        add_action('admin_head', [$this, 'tidyEntries']);
        add_filter('submenu_file', [$this, 'currentEntry'], 10, 2);
    }

    /**
     * Leaves "Comments" as the only entry (`admin_head`: access to the page has been checked, the menu is not printed
     * yet). WordPress drops a single entry that opens the same page as its menu, which is what a moderator has, and
     * "Quelora" alone does not say what it opens: the entry is put back.
     */
    public function tidyEntries(): void
    {
        remove_submenu_page(AdminPage::SLUG, StatusPage::SLUG);
        if ([] === ($GLOBALS['submenu'][AdminPage::SLUG] ?? [])) {
            $this->addEntry();
        }
    }

    /**
     * Highlights "Comments" on every page of the menu (`submenu_file`), the Status page among them.
     *
     * @param mixed $submenuFile The entry WordPress would highlight (null: decided by the page).
     * @param mixed $parentFile  The menu the page belongs to.
     */
    public function currentEntry(mixed $submenuFile, mixed $parentFile): mixed
    {
        return AdminPage::SLUG === $parentFile ? AdminPage::SLUG : $submenuFile;
    }

    /**
     * Adds the entry, which opens the same page as the menu.
     */
    private function addEntry(): void
    {
        add_submenu_page(
            AdminPage::SLUG,
            __('Quelora Comments', 'quelora-comments'),
            self::ENTRY,
            AdminPage::CAPABILITY,
            AdminPage::SLUG,
            [$this->app, 'render']
        );
    }
}
