<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\App;

use Closure;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;

/**
 * The admin app's sections, as `admin.php?page=quelora-comments&tab=<slug>` (specs/admin-ui-porting.md §4.4). This
 * is the PHP side of admin-app/src/app/tabs.js, which holds the same slugs and capabilities: here they make the
 * submenu entries, there the tab bar and the "not allowed" view. The admin API checks the capabilities again.
 *
 * The Cloud tab (Quelora Cloud: the connection, the move to the cloud and back, the promotion of decision D101)
 * follows Settings; the Usage tab (stage 10) follows Jobs. The setup wizard has no menu entry: it is reached from the
 * settings. The app's debug-only component check (`tab=components`) is not listed here. The Gamification section,
 * which the app draws itself (task 7.7), follows the Usage one while the plugin's gamification extension is known,
 * whether it is on or off: it holds the switch that turns it on. The sections of the enabled extensions (AdminScreen)
 * follow the plugin's.
 */
final class AdminTabs
{
    /** The section shown without a `tab` parameter. */
    public const DEFAULT = 'dashboard';

    /** The Cloud tab (task 5.9, admin-app/src/pages/CloudPage.jsx): after Settings, before Jobs. */
    public const CLOUD = 'cloud';

    /** The Usage tab (stage 10, admin-app/src/pages/UsagePage.jsx): what the plugin costs the server. After Jobs. */
    public const USAGE = 'usage';

    /** The app's own section of the gamification extension (admin-app/src/pages/GamificationPage.jsx). */
    public const GAMIFICATION = 'gamification';

    /** @var (Closure(): list<string>)|null */
    private ?Closure $appScreens;

    /**
     * @param ExtensionPoints|null               $extensions The enabled extensions' sections; null for none.
     * @param (Closure(): list<string>)|null     $appScreens The app's own extension sections the site offers (the
     *                                                       slugs of AdminBootstrap's `appScreens`); null for none.
     */
    public function __construct(private ?ExtensionPoints $extensions = null, ?Closure $appScreens = null)
    {
        $this->appScreens = $appScreens;
    }

    /**
     * The sections with a menu entry, in menu order: slug => [label, capability].
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public function inMenu(): array
    {
        $tabs = [
            'dashboard' => [__('Dashboard', 'quelora-comments'), AdminCapability::ANALYTICS],
            'posts' => [__('Posts', 'quelora-comments'), AdminCapability::CONTENT],
            'reports' => [__('Reports', 'quelora-comments'), AdminCapability::CONTENT],
            'users' => [__('Profiles', 'quelora-comments'), AdminCapability::CONTENT],
            'trash' => [__('Trash', 'quelora-comments'), AdminCapability::CONTENT],
            'analytics' => [__('Analytics', 'quelora-comments'), AdminCapability::ANALYTICS],
            'settings' => [__('Settings', 'quelora-comments'), AdminCapability::SETTINGS],
            self::CLOUD => [__('Quelora Cloud', 'quelora-comments'), AdminCapability::CLOUD],
            'jobs' => [__('Jobs', 'quelora-comments'), AdminCapability::JOBS],
            self::USAGE => [__('Usage', 'quelora-comments'), AdminCapability::USAGE],
        ];
        if (null !== $this->appScreens && in_array(self::GAMIFICATION, ($this->appScreens)(), true)) {
            $tabs[self::GAMIFICATION] = [__('Gamification', 'quelora-comments'), AdminCapability::SETTINGS];
        }
        foreach (null === $this->extensions ? [] : $this->extensions->screens() as $screen) {
            $tabs[$screen->slug] = [$screen->label, $screen->capability];
        }

        return $tabs;
    }

    /**
     * The menu slug of a section: the page's own slug for the default one, so the page's first entry is it; a URL
     * relative to wp-admin for the others, which WordPress prints as a plain link to the same page.
     */
    public function menuSlug(string $tab): string
    {
        return self::DEFAULT === $tab ? AdminPage::SLUG : 'admin.php?page=' . AdminPage::SLUG . '&tab=' . $tab;
    }
}
