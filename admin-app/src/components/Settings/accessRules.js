/**
 * Rules of Settings → Access protection (task 6.9, decision D140), without React, so the unit tests read them. The
 * server validates everything again; these only guide the form.
 *
 * SPDX-License-Identifier: MIT
 */

/** The lowest read limit accepted, apart from 0 (off), and the highest. */
export const LIMIT_MIN = 10;
export const LIMIT_MAX = 1000000;

/**
 * Whether a read limit field's text is not a limit the server accepts: 0, or a whole number from LIMIT_MIN to
 * LIMIT_MAX.
 *
 * @param {string} text The field.
 * @return {boolean} True when it is invalid.
 */
export function limitError( text ) {
	if ( ! /^\d{1,7}$/.test( text ) ) {
		return true;
	}
	const value = Number( text );
	return value !== 0 && ( value < LIMIT_MIN || value > LIMIT_MAX );
}

/** 2^32: the IPv4 part of an IPv6 address is the remainder of a division by it. */
const LOW32 = 4294967296n;

/**
 * An IPv4 or IPv6 address as a number and its width in bits, or null. IPv4-mapped IPv6 addresses are IPv4.
 *
 * @param {string} text The address.
 * @return {{value: bigint, bits: number}|null} The address.
 */
export function parseAddress( text ) {
	const v4 = /^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/.exec( text );
	if ( v4 ) {
		const parts = v4.slice( 1 ).map( Number );
		if ( parts.some( ( part ) => part > 255 ) ) {
			return null;
		}
		return {
			value: parts.reduce(
				( sum, part ) => sum * 256n + BigInt( part ),
				0n
			),
			bits: 32,
		};
	}
	if ( ! /^[0-9a-f:.]+$/i.test( text ) || ! text.includes( ':' ) ) {
		return null;
	}
	let head = text;
	let tail4 = null;
	const dotted = /^(.*:)(\d{1,3}(?:\.\d{1,3}){3})$/.exec( text );
	if ( dotted ) {
		tail4 = parseAddress( dotted[ 2 ] );
		if ( ! tail4 ) {
			return null;
		}
		head = `${ dotted[ 1 ] }0:0`;
	}
	const halves = head.split( '::' );
	if ( halves.length > 2 ) {
		return null;
	}
	const groups = ( half ) => ( half === '' ? [] : half.split( ':' ) );
	const left = groups( halves[ 0 ] );
	const right = halves.length === 2 ? groups( halves[ 1 ] ) : [];
	const missing = 8 - left.length - right.length;
	if (
		( halves.length === 2 && missing < 1 ) ||
		( halves.length === 1 && missing !== 0 )
	) {
		return null;
	}
	const all = [ ...left, ...Array( missing ).fill( '0' ), ...right ];
	if ( all.some( ( group ) => ! /^[0-9a-f]{1,4}$/i.test( group ) ) ) {
		return null;
	}
	let value = all.reduce(
		( sum, group ) => sum * 65536n + BigInt( parseInt( group, 16 ) ),
		0n
	);
	if ( tail4 ) {
		value = ( value / LOW32 ) * LOW32 + tail4.value;
	}
	if ( value / LOW32 === 0xffffn ) {
		return { value: value % LOW32, bits: 32 };
	}
	return { value, bits: 128 };
}

/**
 * Whether a block list value (an address or CIDR range) covers an address, so that adding it would block the
 * administrator's own requests to the comment API.
 *
 * @param {string} value   The value typed.
 * @param {string} address The administrator's address as the site sees it.
 * @return {boolean} True when the value covers the address.
 */
export function blockCovers( value, address ) {
	const parts = value.trim().split( '/' );
	const text = parts[ 0 ];
	const range = parseAddress( text || '' );
	const client = parseAddress( address || '' );
	if ( ! range || ! client || range.bits !== client.bits ) {
		return false;
	}
	const prefixText = parts[ 1 ];
	let prefix = range.bits;
	if ( prefixText !== undefined ) {
		if ( ! /^\d{1,3}$/.test( prefixText ) ) {
			return false;
		}
		// An IPv4-mapped range counts its prefix from the 97th bit.
		prefix =
			Number( prefixText ) -
			( range.bits === 32 && text.includes( ':' ) ? 96 : 0 );
		if ( prefix < 0 || prefix > range.bits ) {
			return false;
		}
	}
	const divisor = 2n ** BigInt( range.bits - prefix );
	return range.value / divisor === client.value / divisor;
}
