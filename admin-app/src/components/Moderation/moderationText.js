/**
 * Texts of the moderation screens (specs/admin-ui-porting.md T13, T14): their confirmations, the search highlight
 * and the shortened texts. Ported from quelora-dashboard (src/pages/PostCommentsPage.jsx and ReportsPage.jsx).
 *
 * The dashboard rendered some of these strings as HTML: its translations hold markup (`<strong>`, `<br/>`, `<i>`)
 * and a user name or a comment was interpolated into them unescaped (defect C2). Here a translation with a user's
 * value becomes plain text first and the value goes in afterwards, unchanged: the dialogs render text only, so the
 * value shows exactly as written, markup included.
 *
 * SPDX-License-Identifier: MIT
 */

/** Marks where an interpolated value goes while its translation is turned into text. */
const SLOT = '\u0001';

/**
 * A translation with markup as plain text with the values in it: `<br/>` becomes a line break, other tags and the
 * Markdown emphasis some languages use instead (`**`) go, runs of spaces become one, and only then the values are
 * put in, as they are.
 *
 * @param {(key: string, options?: Object) => string} t      i18next's `t`.
 * @param {string}                                    key    The translation's key.
 * @param {Object<string, string>}                    values The interpolated values: user data, never parsed.
 * @return {string} The text.
 */
export function plainTranslation( t, key, values = {} ) {
	const names = Object.keys( values );
	const slots = Object.fromEntries(
		names.map( ( name, index ) => [ name, `${ SLOT }${ index }${ SLOT }` ] )
	);
	const text = String( t( key, slots ) )
		.replace( /<br\s*\/?>/gi, '\n' )
		.replace( /<[^>]*>/g, '' )
		.replace( /\*\*/g, '' )
		.replace( /[ \t]+/g, ' ' )
		.replace( / ?\n ?/g, '\n' )
		.replace( /\n{3,}/g, '\n\n' )
		.trim();

	return text.replace(
		new RegExp( `${ SLOT }(\\d+)${ SLOT }`, 'g' ),
		( slot, index ) => toText( values[ names[ Number( index ) ] ] )
	);
}

/**
 * A text cut into the parts that match a search term and the parts that do not, case-insensitively. The term is
 * matched literally: the dashboard built a regular expression from it, so a term like `(` broke the screen.
 *
 * @param {string|null|undefined} text The text.
 * @param {string|null|undefined} term The search term.
 * @return {Array<{text: string, match: boolean}>} The parts, in order; one part without a term.
 */
export function highlightParts( text, term ) {
	const value = toText( text );
	if ( ! term ) {
		return [ { text: value, match: false } ];
	}
	const pattern = new RegExp( `(${ escapeRegExp( term ) })`, 'gi' );

	return value
		.split( pattern )
		.filter( ( part ) => part !== '' )
		.map( ( part ) => ( {
			text: part,
			match: part.toLowerCase() === term.toLowerCase(),
		} ) );
}

/**
 * A text shortened to `max` characters, with `...` when it was longer.
 *
 * @param {string|null|undefined} text  The text.
 * @param {number}                [max] The length kept.
 * @return {string} The text.
 */
export function truncateText( text, max = 150 ) {
	const value = toText( text );

	return value.length > max ? `${ value.substring( 0, max ) }...` : value;
}

/**
 * Whether a search term appears in a text, case-insensitively: replies matching the search start expanded.
 *
 * @param {string|null|undefined} text The text.
 * @param {string}                term The search term.
 * @return {boolean} Whether it appears.
 */
export function mentions( text, term ) {
	return (
		Boolean( term ) &&
		toText( text ).toLowerCase().includes( term.toLowerCase() )
	);
}

/**
 * The message of a failed request: what the API module threw (a string), the API's `error`, or the fallback.
 *
 * @param {unknown} error    The rejection.
 * @param {string}  fallback The screen's own message.
 * @return {string} The text.
 */
export function failureText( error, fallback ) {
	if ( typeof error === 'string' && error !== '' ) {
		return error;
	}
	const message = error?.response?.data?.error;

	return typeof message === 'string' && message !== '' ? message : fallback;
}

/**
 * @param {string} value Any text.
 * @return {string} The text with the regular expression's special characters escaped.
 */
function escapeRegExp( value ) {
	return value.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );
}

/**
 * @param {unknown} value Any value.
 * @return {string} The value as text, `''` for null and undefined.
 */
function toText( value ) {
	return value === null || value === undefined ? '' : String( value );
}
