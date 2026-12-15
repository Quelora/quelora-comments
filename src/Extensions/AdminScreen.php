<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions;

use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;

/**
 * A section an extension adds to the admin app while it is on (ExtensionHooks::adminScreen(), specs/gamification.md
 * §11.1 item 9): a tab and a wp-admin submenu entry at `admin.php?page=quelora-comments&tab=<slug>`, after the
 * plugin's own sections.
 *
 * The app's page loads the script (for users with the capability, before the app's own) and the script registers the
 * screen by slug: `window.QueloraCommentsAdminScreens["<slug>"] = { mount(element, context) { …; return unmount; } }`,
 * where `context` holds `restRoot`, `nonce`, `locale` and `caps` (admin-app/src/app/ExtensionScreen.jsx; dark mode is
 * the `quelora-comments-dark` class on `<html>`). The screen draws itself into the element and calls the admin API
 * with the nonce like the app does; `unmount` (optional) runs when the user leaves the section.
 *
 * @immutable
 */
final class AdminScreen
{
    /** The slugs of the plugin's own sections (AdminTabs, admin-app/src/app/tabs.js). */
    public const RESERVED = ['dashboard', 'posts', 'reports', 'users', 'trash', 'analytics', 'settings', 'jobs',
        'gamification', 'setup', 'components'];

    /**
     * @param string       $slug         The `tab` parameter: lowercase letters, digits and `-`, not a slug of the
     *                                   plugin's own sections.
     * @param string       $label        The tab and menu label, already translated.
     * @param string       $capability   AdminCapability::CONTENT (`moderate_comments`) or SETTINGS
     *                                   (`manage_options`).
     * @param string       $script       The script's URL.
     * @param string|null  $style        A stylesheet's URL, if any.
     * @param list<string> $dependencies WordPress script handles the script needs besides the app.
     * @param string       $version      The version WordPress appends to both URLs.
     * @throws InvalidArgumentException When the slug or the capability is not one of the above.
     */
    public function __construct(
        public string $slug,
        public string $label,
        public string $capability,
        public string $script,
        public ?string $style = null,
        public array $dependencies = [],
        public string $version = ''
    ) {
        if (1 !== preg_match('/^[a-z][a-z0-9-]{0,31}$/D', $slug) || in_array($slug, self::RESERVED, true)) {
            throw new InvalidArgumentException(
                'A screen slug is 1 to 32 lowercase letters, digits or "-", not a section of the plugin.'
            );
        }
        if (!in_array($capability, [AdminCapability::CONTENT, AdminCapability::SETTINGS], true)) {
            throw new InvalidArgumentException('A screen needs moderate_comments or manage_options.');
        }
    }
}
