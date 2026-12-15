<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\App;

use Quelora\Comments\Extensions\ExtensionPoints;

/**
 * The admin app's script and stylesheet (`build/`, made by `npm run build` from `admin-app/`), enqueued on the
 * app's own screen only.
 *
 * `build/admin-app.asset.php` lists the WordPress scripts the bundle uses instead of bundling them (React, ReactDOM,
 * the JSX runtime, `wp-element`) and a hash of the build for cache busting (BuildAsset). Lazily loaded parts of the
 * app (the user's language, later screens) are fetched from the same folder by the bundle itself. The scripts and
 * stylesheets of the enabled extensions' sections (AdminScreen) the user may open are enqueued before the app, so
 * their screens are registered when the app starts.
 */
final class AdminAssets
{
    /**
     * Handle of the script and of the stylesheet.
     */
    public const HANDLE = 'quelora-comments-admin';

    /**
     * The head script that marks the page dark before the first paint.
     */
    public const MODE_HANDLE = 'quelora-comments-admin-mode';

    /**
     * The class on `<html>` while the app is in dark mode.
     */
    public const DARK_CLASS = 'quelora-comments-dark';

    /**
     * The page around the app in dark mode: WordPress's dark tokens (admin-app/src/platform/theme/wpTokens.js).
     */
    private const DARK_PAGE_CSS = 'html.quelora-comments-dark,html.quelora-comments-dark body,'
        . 'html.quelora-comments-dark #wpcontent,html.quelora-comments-dark #wpfooter{background-color:#1e1e1e;}'
        . 'html.quelora-comments-dark .wrap > h1,html.quelora-comments-dark #wpfooter{color:#f0f0f0;}'
        . 'html.quelora-comments-dark #wpfooter a{color:#72aee6;}';

    /** Handle prefix of the extensions' section scripts and stylesheets. */
    public const SCREEN_HANDLE_PREFIX = 'quelora-comments-screen-';

    /** The build's entry. */
    private const ENTRY = 'admin-app';

    /**
     * The app with the component catalog (the Components tab, for the end-to-end tests), built in its own folder
     * when its source is there; the release zip ships neither, so the app's own build never references it.
     */
    private const CATALOG_ENTRY = 'catalog/admin-catalog';

    private BuildAsset $build;

    /**
     * @param string         $pluginDir Absolute path of the plugin folder, with a trailing slash.
     * @param string         $pluginUrl URL of the plugin folder, with a trailing slash.
     * @param AdminBootstrap $bootstrap The data the app reads at start.
     * @param ExtensionPoints|null $extensions The enabled extensions' sections; null for none.
     */
    public function __construct(
        string $pluginDir,
        string $pluginUrl,
        private AdminBootstrap $bootstrap,
        private ?ExtensionPoints $extensions = null
    ) {
        $this->build = new BuildAsset($pluginDir, $pluginUrl);
    }

    /**
     * Whether the app is built (a development checkout may not be).
     */
    public function isBuilt(): bool
    {
        return $this->build->exists(self::ENTRY);
    }

    /**
     * Enqueues the app and prints its bootstrap data before it (`load-{page hook}`).
     */
    public function enqueue(): void
    {
        $entry = self::catalog($this->build) ? self::CATALOG_ENTRY : self::ENTRY;
        $asset = $this->build->asset($entry);
        if (null === $asset) {
            return;
        }
        $this->enqueueScreens();
        wp_enqueue_script(
            self::HANDLE,
            $this->build->url($entry . '.js'),
            $asset['dependencies'],
            $asset['version'],
            true
        );
        wp_enqueue_style(self::HANDLE, $this->build->url($entry . '.css'), [], $asset['version']);
        wp_add_inline_script(self::HANDLE, AdminBootstrap::script($this->bootstrap->data()), 'before');
        $this->enqueueDarkPage($asset['version']);
    }

    /**
     * Whether the app with the component catalog is loaded: under `WP_DEBUG`, when its build is there.
     */
    public static function catalog(BuildAsset $build): bool
    {
        return defined('WP_DEBUG') && WP_DEBUG && $build->exists(self::CATALOG_ENTRY);
    }

    /**
     * The extensions' sections the user may open.
     */
    private function enqueueScreens(): void
    {
        foreach (null === $this->extensions ? [] : $this->extensions->screens() as $screen) {
            if (!current_user_can($screen->capability)) {
                continue;
            }
            $handle = self::SCREEN_HANDLE_PREFIX . $screen->slug;
            wp_enqueue_script($handle, $screen->script, $screen->dependencies, $screen->version, true);
            if (null !== $screen->style) {
                wp_enqueue_style($handle, $screen->style, [], $screen->version);
            }
        }
    }

    /**
     * Darkens the whole page, not only the app, when the user picked dark mode (decision D57): the class goes on
     * `<html>` from the page's head, before the first paint, where the app keeps it in step with the switch
     * (admin-app/src/platform/theme/useThemeMode.js). Only this page loads it, so other admin pages keep their
     * colors.
     *
     * @param string $version The app's build version; the handle has no file, but WordPress.org asks for one.
     */
    private function enqueueDarkPage(string $version): void
    {
        wp_add_inline_style(self::HANDLE, self::DARK_PAGE_CSS);
        wp_register_script(self::MODE_HANDLE, false, [], $version, false);
        wp_enqueue_script(self::MODE_HANDLE);
        wp_add_inline_script(
            self::MODE_HANDLE,
            sprintf(
                'try{if(window.localStorage.getItem(%s)==="dark"){'
                . 'document.documentElement.classList.add(%s);}}catch(e){}',
                wp_json_encode('qlc:theme:' . get_current_user_id()),
                wp_json_encode(self::DARK_CLASS)
            )
        );
    }
}
