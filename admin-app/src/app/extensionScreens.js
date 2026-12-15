/**
 * The sections the enabled extensions add to the app (src/Extensions/AdminScreen.php, specs/gamification.md §11.1
 * item 9): their tabs, from the bootstrap's `screens`, and the screens their scripts register on
 * `window.QueloraCommentsAdminScreens` (ExtensionScreen.jsx).
 *
 * SPDX-License-Identifier: MIT
 */

/**
 * The tabs of the extensions' sections, after the app's own. Their labels come translated; a slug the app already
 * uses, a repeated one or a malformed entry is ignored.
 *
 * @param {Array<Object>|undefined} screens The bootstrap's `screens` (`slug`, `label`, `cap`).
 * @param {Array<string>}           taken   The app's own slugs.
 * @return {Array<Object>} The tabs (`slug`, `label`, `cap`, `inBar`, `extension`).
 */
export function screenTabs( screens, taken ) {
	const seen = new Set( taken );
	const tabs = [];
	for ( const screen of Array.isArray( screens ) ? screens : [] ) {
		if (
			! screen ||
			typeof screen.slug !== 'string' ||
			typeof screen.cap !== 'string' ||
			seen.has( screen.slug )
		) {
			continue;
		}
		seen.add( screen.slug );
		tabs.push( {
			slug: screen.slug,
			label: String( screen.label ?? screen.slug ),
			cap: screen.cap,
			inBar: true,
			extension: true,
		} );
	}
	return tabs;
}

/**
 * The screen an extension registered for a slug.
 *
 * @param {string} slug   The section.
 * @param {Object} [host] Where the scripts register (the window).
 * @return {{mount: (element: HTMLElement, context: Object) => ((() => void)|undefined)}|null} The screen, or null.
 */
export function screenOf( slug, host = globalThis.window ) {
	const screens = host ? host.QueloraCommentsAdminScreens : undefined;
	const screen =
		screens && Object.prototype.hasOwnProperty.call( screens, slug )
			? screens[ slug ]
			: null;
	return screen && typeof screen.mount === 'function' ? screen : null;
}
