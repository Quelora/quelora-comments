/**
 * Dates and hosts as the Cloud tab shows them.
 *
 * SPDX-License-Identifier: MIT
 */

/**
 * A time in the user's language.
 *
 * @param {number|string|null} value    Unix seconds, epoch milliseconds or an ISO string.
 * @param {string}             language The app's language.
 * @return {string} The time, or an empty string.
 */
export function formatTime( value, language ) {
	if ( value === null || value === undefined || value === '' ) {
		return '';
	}
	let date;
	if ( typeof value === 'number' ) {
		date = new Date( value < 1e12 ? value * 1000 : value );
	} else {
		date = new Date( value );
	}
	if ( Number.isNaN( date.getTime() ) ) {
		return '';
	}
	try {
		return date.toLocaleString( language, {
			dateStyle: 'medium',
			timeStyle: 'short',
		} );
	} catch {
		return date.toLocaleString();
	}
}

/**
 * The host of a URL, or the URL itself when it does not parse.
 *
 * @param {?string} url The URL.
 * @return {string} The host.
 */
export function hostOf( url ) {
	if ( ! url ) {
		return '';
	}
	try {
		return new URL( url ).host;
	} catch {
		return String( url );
	}
}
