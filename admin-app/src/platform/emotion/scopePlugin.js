/**
 * SPDX-License-Identifier: MIT
 */

/**
 * A stylis plugin that puts the app's root selector in front of every style rule emotion writes, so MUI's rules
 * only match inside the app and outrank wp-admin's element and attribute selectors (one ID beats them all;
 * specs/admin-ui-porting.md §4.5). Rules inside `@keyframes` are steps, not selectors, and stay as they are.
 *
 * @param {string} scope The root selector, e.g. `#quelora-comments-root`.
 * @return {import("stylis").Middleware} The stylis plugin.
 */
export const scopePlugin = ( scope ) => ( element ) => {
	if ( element.type !== 'rule' || element.parent?.type === '@keyframes' ) {
		return;
	}
	element.props = element.props.map( ( selector ) =>
		selector.startsWith( scope ) ? selector : `${ scope } ${ selector }`
	);
};
