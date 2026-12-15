/**
 * What the posts and trash screens share (specs/admin-ui-porting.md T12): their lists' configurations for
 * usePaginatedList and the cell texts. Ported from quelora-dashboard (src/pages/ClientPostsPage.jsx and
 * src/pages/TrashPage.jsx), where each page held a copy.
 *
 * SPDX-License-Identifier: MIT
 */

/** The posts list: active posts, newest first (P1). The original's `isLive` filter is gone (no live mode). */
export const POSTS_LIST = Object.freeze( {
	sort: 'created_at',
	order: 'desc',
	filters: { deleted: false },
} );

/** The trash: trashed posts, most recently trashed first (P1 with `deleted=true`). */
export const TRASH_LIST = Object.freeze( {
	sort: 'deleted_at',
	order: 'desc',
	filters: { deleted: true },
} );

/**
 * The category filter's input and the category cell: letters (with Spanish accents), digits, spaces and hyphens,
 * at most 30 characters.
 *
 * @param {string|number|null|undefined} input The value.
 * @return {string} The cleaned text.
 */
export function cleanTextInput( input ) {
	if ( ! input ) {
		return '';
	}
	return input
		.toString()
		.replace( /[^a-zA-Z0-9áéíóúÁÉÍÓÚñÑüÜ\s-]/g, '' )
		.substring( 0, 30 )
		.trim();
}

/**
 * The reference cell: its last five characters, or `--`.
 *
 * @param {string|undefined} reference The post's reference (its link).
 * @return {string} The text.
 */
export function shortReference( reference ) {
	return reference ? `...${ reference.slice( -5 ) }` : '--';
}

/**
 * The category cell, `General` when the post has none.
 *
 * @param {Object} post A row of P1.
 * @return {string} The text.
 */
export function categoryOf( post ) {
	return cleanTextInput( post.config?.category ) || 'General';
}

/**
 * The trash's date cell: when the post was trashed, or created when that is unknown.
 *
 * @param {Object} post A row of P1.
 * @return {string} An ISO date.
 */
export function trashedAt( post ) {
	return post.deleted_at || post.created_at;
}

/**
 * The text of a failed trash or restore request: the API's message, else the fallback.
 *
 * @param {Object} error    The rejection.
 * @param {string} fallback The screen's own message.
 * @return {string} The text.
 */
export function errorText( error, fallback ) {
	const message = error?.response?.data?.error;
	return typeof message === 'string' && message !== '' ? message : fallback;
}
