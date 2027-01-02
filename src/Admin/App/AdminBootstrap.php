<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\App;

use Closure;
use Quelora\Comments\Admin\Notices\UserNotices;
use Quelora\Comments\Admin\Status\ClosedComments;
use Quelora\Comments\Admin\StatusPage;
use Quelora\Comments\Cloud\Availability\CloudAvailability;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Http\CloudStatus;
use Quelora\Comments\Cloud\Sync\CloudSyncPause;
use Quelora\Comments\Extensions\AdminScreen;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Cache\WordPressTransients;
use Quelora\Comments\Infrastructure\Settings\SetupState;

/**
 * The data the admin app reads at start (`window.QueloraCommentsAdmin`, admin-app/src/platform/bootstrap.js): where
 * the admin API is and the nonce it needs, who the user is and in which language, what the user may do, and whether
 * the site is set up (`configured`: false sends administrators to the setup wizard, SetupState). The setup wizard's
 * sign-in step reads `auth`: WordPress's login and registration screens and whether visitors may register. The post
 * editors' scripts get the same data with the edited post added (`post`, src/Admin/Editor/PostEditor.php). While
 * extensions add sections (AdminScreen), `screens` lists them: `slug`, `label` and `cap`. `appScreens` lists the
 * sections of the plugin's own extensions that the app draws itself and the site offers, on or off (GAMIFICATION);
 * with gamification among them, `gamificationAssetBaseUrl` is the folder its images' paths are relative to. `mode`
 * is the site's mode (`local`, `migrating`, `cloud`, CloudMode); in cloud mode `cloudDashboardUrl`
 * is the cloud dashboard's address the integration config reported (CloudStatus), or null, for the links out to what
 * the cloud manages (decision D100), `cloudProblem` the code of the refusal that paused the cloud jobs, or null
 * (the app shell's notice slot points to the Cloud tab), `cloudSuspended` whether the site's tenant is known to be
 * suspended (decision D150, the same slot), and `cloudReadOnly` whether it is known to be read-only (decision D154,
 * the same slot). `cloudOpen` is whether the last answer of Quelora Cloud's availability switch the Cloud tab kept
 * says the cloud takes new sites (decision D165; read from the kept answer, never asked here; true outside local
 * mode): the Dashboard tab's line about Quelora Cloud waits for it. `notices` (the admin page only, UserNotices):
 * whether the
 * user dismissed the Dashboard tab's line about Quelora Cloud (decision D101), whether it is time for its line about a
 * review in the WordPress.org directory, and the plugin version whose "What's new" they last saw (decision D102).
 * `statusUrl` (the admin page only, administrators) is the address of the Status page, which the tab bar links, and
 * `commentsClosed` what WordPress keeps closed to comments and where to open it, or null (ClosedComments).
 * Nothing secret: the page is shown only to users who may open it.
 */
final class AdminBootstrap
{
    /**
     * The app's own section of the gamification extension (admin-app/src/pages/GamificationPage.jsx), offered while
     * the extension is known, on or off: the section holds the switch that turns it on.
     */
    public const GAMIFICATION = 'gamification';

    /** @var (Closure(): list<string>)|null */
    private ?Closure $appScreens;

    /**
     * @param string                         $version     The plugin version.
     * @param SetupState                     $setup       Whether the site is set up.
     * @param ExtensionPoints|null           $extensions  The enabled extensions' sections; null for none.
     * @param (Closure(): list<string>)|null $appScreens  The app's own extension sections the site offers; null for
     *                                                    none.
     * @param CloudMode|null                 $mode        The site's mode; null for local.
     * @param CloudStatus|null               $cloudStatus What the cloud last reported; null for nothing.
     * @param CloudSyncPause|null            $syncPause   Why the cloud jobs wait, in cloud mode; null for nothing.
     * @param UserNotices|null               $notices     What the user dismissed and saw; null where the page has no
     *                                                    notice slot (the post editors).
     * @param ClosedComments|null            $closed      Whether WordPress keeps comments closed; null where the page
     *                                                    does not say it (the post editors).
     */
    public function __construct(
        private string $version,
        private SetupState $setup,
        private ?ExtensionPoints $extensions = null,
        ?Closure $appScreens = null,
        private ?CloudMode $mode = null,
        private ?CloudStatus $cloudStatus = null,
        private ?CloudSyncPause $syncPause = null,
        private ?UserNotices $notices = null,
        private ?ClosedComments $closed = null
    ) {
        $this->appScreens = $appScreens;
    }

    /**
     * The data, for the current user.
     *
     * @return array<string, mixed>
     */
    public function data(): array
    {
        $user = wp_get_current_user();

        $data = [
            'restRoot' => esc_url_raw(rest_url('quelora/v1/admin/')),
            'nonce' => wp_create_nonce('wp_rest'),
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'adminPageUrl' => admin_url('admin.php?page=' . AdminPage::SLUG),
            'locale' => get_user_locale(),
            'site' => [
                // Stored HTML-escaped (sanitize_option); the app renders text, which React escapes itself.
                'name' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
                'url' => home_url(),
                'locale' => get_locale(),
            ],
            'user' => [
                'id' => $user->ID,
                'displayName' => $user->display_name,
            ],
            'caps' => [
                'manage_options' => current_user_can('manage_options'),
                'moderate_comments' => current_user_can('moderate_comments'),
            ],
            'configured' => $this->setup->isConfigured(),
            'auth' => [
                'loginUrl' => wp_login_url(),
                'registrationUrl' => wp_registration_url(),
                'canRegister' => (bool) get_option('users_can_register'),
                'settingsUrl' => admin_url('options-general.php'),
            ],
            // The debug sections (the component catalog) are in the catalog's build, which the release zip does not
            // ship (AdminAssets).
            'debug' => AdminAssets::catalog(new BuildAsset(dirname(__DIR__, 3) . '/', '')),
            'version' => $this->version,
        ];
        if (null !== $this->appScreens) {
            $data['appScreens'] = ($this->appScreens)();
            if (in_array(self::GAMIFICATION, $data['appScreens'], true)) {
                // The plugin's upload folder, which the images' paths (`/gamification/<file>`, specs/gamification.md
                // §6.12) are relative to, as the widget's `assetBaseUrl`.
                $data['gamificationAssetBaseUrl'] = untrailingslashit(
                    (string) wp_upload_dir(null, false)['baseurl']
                ) . '/quelora-comments';
            }
        }
        if (null !== $this->mode) {
            $data['mode'] = $this->mode->current();
            // The status option is not autoloaded: read only in cloud mode, where the links need it.
            $data['cloudDashboardUrl'] = CloudMode::CLOUD === $data['mode']
                ? $this->cloudStatus?->dashboardUrl()
                : null;
            $paused = CloudMode::CLOUD === $data['mode'] ? $this->syncPause?->current() : null;
            $data['cloudProblem'] = null === $paused ? null : $paused['code'];
            // Decision D150: the app shell's notice slot says it on the plugin's own screens, nowhere else.
            $data['cloudSuspended'] = CloudMode::CLOUD === $data['mode']
                && true === $this->cloudStatus?->tenantSuspended();
            // Decision D154: a read-only tenant takes no new comments; the same slot says it.
            $data['cloudReadOnly'] = CloudMode::CLOUD === $data['mode']
                && true === $this->cloudStatus?->tenantReadOnly();
            // Decision D165: the promotion waits for an open cloud, known from the Cloud tab's kept answer.
            $data['cloudOpen'] = CloudMode::LOCAL !== $data['mode']
                || CloudAvailability::knownOpen(new WordPressTransients());
        }
        if (null !== $this->notices) {
            $data['notices'] = $this->notices->forUser($user->ID, true);
        }
        if (null !== $this->closed && $data['caps']['manage_options']) {
            $data['statusUrl'] = admin_url('admin.php?page=' . StatusPage::SLUG);
            $data['commentsClosed'] = $this->closed->current();
        }
        $screens = null === $this->extensions ? [] : $this->extensions->screens();
        if ([] !== $screens) {
            $data['screens'] = array_map(
                static fn (AdminScreen $screen): array => [
                    'slug' => $screen->slug,
                    'label' => $screen->label,
                    'cap' => $screen->capability,
                ],
                $screens
            );
        }

        return $data;
    }

    /**
     * The inline script that sets the data before a script reads it. HEX flags: no `<`, `>`, `&` or quote reaches
     * the inline script as is, whatever a site name or a post's settings contain.
     *
     * @param array<string, mixed> $data
     */
    public static function script(array $data): string
    {
        $json = (string) wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return 'window.QueloraCommentsAdmin = ' . $json . ';';
    }
}
