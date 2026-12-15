/**
 * Moves wp-admin's highlight in the Quelora submenu to the entry of the current section, when the app changes
 * section without a reload (on a reload PHP highlights it: src/Admin/AdminMenu.php). Plain DOM: the menu is not
 * React's.
 *
 * SPDX-License-Identifier: MIT
 */

/** The admin page's slug, the `page` parameter of every entry of the app. */
const PAGE_SLUG = 'quelora-comments';

/**
 * Highlights the submenu entry of a section, or none when the section has no entry.
 *
 * @param {string} tab        The section's slug.
 * @param {string} defaultTab The section of entries without a `tab` parameter.
 */
export function highlightSubmenu( tab, defaultTab ) {
	const menu = document.getElementById( `toplevel_page_${ PAGE_SLUG }` );
	if ( ! menu ) {
		return;
	}
	menu.querySelectorAll( '.wp-submenu li' ).forEach( ( item ) => {
		const link = item.querySelector( 'a' );
		let current = false;
		if ( link ) {
			const params = new URL( link.href, window.location.href )
				.searchParams;
			current =
				params.get( 'page' ) === PAGE_SLUG &&
				( params.get( 'tab' ) || defaultTab ) === tab;
		}
		item.classList.toggle( 'current', current );
		if ( link ) {
			link.classList.toggle( 'current', current );
			if ( current ) {
				link.setAttribute( 'aria-current', 'page' );
			} else {
				link.removeAttribute( 'aria-current' );
			}
		}
	} );
}
