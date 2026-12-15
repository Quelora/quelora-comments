<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\App;

/**
 * The wp-admin page that hosts the admin app (`admin.php?page=quelora-comments`). The page prints a static heading,
 * the element the app renders into and a fallback without JavaScript; the app draws everything else.
 *
 * The heading and `<hr class="wp-header-end">` are printed here, not by React: wp-admin moves admin notices after
 * `.wp-header-end`, and must not insert them into the part of the page React manages
 * (specs/admin-ui-porting.md §4.3).
 */
final class AdminPage
{
    /**
     * The page's slug, which is also the slug of the plugin's top-level menu.
     */
    public const SLUG = 'quelora-comments';

    /**
     * Whoever moderates comments opens the page (decision D47); the app shows each user only the screens their
     * capabilities allow, and the admin API checks them again.
     */
    public const CAPABILITY = 'moderate_comments';

    /**
     * The id of the element the app renders into; every style of the app is scoped to it.
     */
    public const ROOT_ID = 'quelora-comments-root';

    /**
     * @param AdminAssets $assets The app's script and stylesheet.
     */
    public function __construct(private AdminAssets $assets)
    {
    }

    /**
     * Enqueues the app (`load-{page hook}`, so only on this page).
     */
    public function load(): void
    {
        $this->assets->enqueue();
    }

    /**
     * Prints the page. WordPress checks the capability before calling it from the menu; the check is repeated so
     * the page never renders for anyone else, whoever calls it.
     */
    public function render(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'quelora-comments'), 403);
        }
        echo '<div class="wrap">';
        printf('<h1 class="wp-heading-inline">%s</h1>', esc_html__('Quelora Comments', 'quelora-comments'));
        echo '<hr class="wp-header-end">';
        if (!$this->assets->isBuilt()) {
            printf(
                '<div class="notice notice-error inline"><p>%s</p></div>',
                esc_html__('The admin app is not built: run `npm run build` in the plugin folder.', 'quelora-comments')
            );
            echo '</div>';

            return;
        }
        printf('<div id="%s"></div>', esc_attr(self::ROOT_ID));
        printf('<noscript>%s</noscript>', esc_html__('This page requires JavaScript.', 'quelora-comments'));
        echo '</div>';
    }
}
