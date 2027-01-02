/**
 * The bootstrap object the admin page prints before the app (`window.QueloraCommentsAdmin`,
 * src/Admin/App/AdminBootstrap.php): REST root and nonce, the user's locale and capabilities, whether the site is set
 * up and WordPress's sign-in screens (for the setup wizard); in the post editors, the edited post. Read only.
 *
 * SPDX-License-Identifier: MIT
 */

/**
 * Values used when the object is missing (tests, or a page that did not print it).
 */
const DEFAULTS = Object.freeze( {
	restRoot: '/wp-json/quelora/v1/admin/',
	nonce: '',
	ajaxUrl: '/wp-admin/admin-ajax.php',
	adminPageUrl: '/wp-admin/admin.php?page=quelora-comments',
	locale: 'en_US',
	site: { name: '', url: '', locale: 'en_US' },
	user: { id: 0, displayName: '' },
	caps: { manage_options: false, moderate_comments: false },
	configured: true,
	auth: {
		loginUrl: '/wp-login.php',
		registrationUrl: '/wp-login.php?action=register',
		canRegister: false,
		settingsUrl: '/wp-admin/options-general.php',
	},
	debug: false,
	version: '',
	// The admin page only, for administrators: the Status page, and what WordPress keeps closed to comments.
	statusUrl: null,
	commentsClosed: null,
	// The post editors only: the edited post's `id`, `entity` and effective comment settings (`config`).
	post: null,
} );

/**
 * The bootstrap object, merged over the defaults.
 *
 * @return {Object} The bootstrap values.
 */
export function getBootstrap() {
	const data =
		typeof window !== 'undefined' && window.QueloraCommentsAdmin
			? window.QueloraCommentsAdmin
			: {};
	return { ...DEFAULTS, ...data };
}
