/**
 * The accent color of the user's admin color scheme (decision D79), and the color arithmetic the theme needs.
 *
 * wp-admin exposes the scheme's accent as `--wp-admin-theme-color` (with `-darker-10` and `-darker-20`) on
 * `<body>` (WordPress 6.8 and newer load these for every scheme but Fresh). Where it does not, the accent is the
 * background of core's primary button, which every scheme's stylesheet colors: a hidden `.button-primary` is
 * measured once. The app reads it at start; a scheme change reloads the page anyway.
 *
 * Pure functions but readAdminColor(), which reads the document it is given.
 *
 * SPDX-License-Identifier: MIT
 */

/** WordPress's default accent (the Default "modern" scheme). */
export const DEFAULT_ACCENT = '#3858e9';

/**
 * Parses `#rgb`, `#rrggbb` or `rgb()`/`rgba()` (decimals allowed) into channels.
 *
 * @param {string} value The color.
 * @return {?{r: number, g: number, b: number, a: number}} The channels (0–255, alpha 0–1), or null.
 */
export function parseColor( value ) {
	const text = String( value || '' ).trim();
	let match = text.match( /^#([0-9a-f]{3}|[0-9a-f]{6})$/i );
	if ( match ) {
		const hex =
			match[ 1 ].length === 3
				? match[ 1 ].replace( /./g, ( c ) => c + c )
				: match[ 1 ];
		return {
			r: parseInt( hex.slice( 0, 2 ), 16 ),
			g: parseInt( hex.slice( 2, 4 ), 16 ),
			b: parseInt( hex.slice( 4, 6 ), 16 ),
			a: 1,
		};
	}
	match = text.match( /^rgba?\(([^)]+)\)$/i );
	if ( ! match ) {
		return null;
	}
	const parts = match[ 1 ]
		.split( /[\s,/]+/ )
		.filter( Boolean )
		.map( Number );
	if ( parts.length < 3 || parts.slice( 0, 3 ).some( Number.isNaN ) ) {
		return null;
	}
	const [ r, g, b, a = 1 ] = parts;
	return { r, g, b, a };
}

/**
 * Channels as `#rrggbb`.
 *
 * @param {{r: number, g: number, b: number}} color The channels.
 * @return {string} The hex color.
 */
export function toHex( { r, g, b } ) {
	return (
		'#' +
		[ r, g, b ]
			.map( ( v ) =>
				Math.round( Math.min( 255, Math.max( 0, v ) ) )
					.toString( 16 )
					.padStart( 2, '0' )
			)
			.join( '' )
	);
}

/**
 * Channels as HSL (hue 0–360, saturation and lightness 0–1).
 *
 * @param {{r: number, g: number, b: number}} color The channels.
 * @return {{h: number, s: number, l: number}} The HSL color.
 */
function toHsl( { r, g, b } ) {
	const [ rr, gg, bb ] = [ r / 255, g / 255, b / 255 ];
	const max = Math.max( rr, gg, bb );
	const min = Math.min( rr, gg, bb );
	const l = ( max + min ) / 2;
	if ( max === min ) {
		return { h: 0, s: 0, l };
	}
	const d = max - min;
	const s = l > 0.5 ? d / ( 2 - max - min ) : d / ( max + min );
	let h;
	if ( max === rr ) {
		h = ( gg - bb ) / d + ( gg < bb ? 6 : 0 );
	} else if ( max === gg ) {
		h = ( bb - rr ) / d + 2;
	} else {
		h = ( rr - gg ) / d + 4;
	}
	return { h: h * 60, s, l };
}

/**
 * HSL as channels.
 *
 * @param {{h: number, s: number, l: number}} color The HSL color.
 * @return {{r: number, g: number, b: number}} The channels.
 */
function fromHsl( { h, s, l } ) {
	const k = ( n ) => ( n + h / 30 ) % 12;
	const a = s * Math.min( l, 1 - l );
	const f = ( n ) =>
		l - a * Math.max( -1, Math.min( k( n ) - 3, 9 - k( n ), 1 ) );
	return { r: f( 0 ) * 255, g: f( 8 ) * 255, b: f( 4 ) * 255 };
}

/**
 * A color with its HSL lightness lowered, as Sass's `darken()` (WordPress's darker-10 and darker-20 are
 * `darken( color, 5% )` and `darken( color, 10% )`).
 *
 * @param {string} color  The color.
 * @param {number} amount Lightness to remove (0–1).
 * @return {string} The hex color.
 */
export function darken( color, amount ) {
	const hsl = toHsl( parseColor( color ) );
	return toHex( fromHsl( { ...hsl, l: Math.max( 0, hsl.l - amount ) } ) );
}

/**
 * A color's hue (0–360).
 *
 * @param {string} color The color.
 * @return {number} The hue.
 */
export function hueOf( color ) {
	return toHsl( parseColor( color ) ).h;
}

/**
 * Mixes a color with another.
 *
 * @param {string} color  The color.
 * @param {string} other  The color mixed in.
 * @param {number} weight Share of `other` (0–1).
 * @return {string} The hex color.
 */
export function mix( color, other, weight ) {
	const a = parseColor( color );
	const b = parseColor( other );
	return toHex( {
		r: a.r + ( b.r - a.r ) * weight,
		g: a.g + ( b.g - a.g ) * weight,
		b: a.b + ( b.b - a.b ) * weight,
	} );
}

/**
 * WCAG relative luminance.
 *
 * @param {string} color The color.
 * @return {number} The luminance (0–1).
 */
function luminance( color ) {
	const { r, g, b } = parseColor( color );
	const channel = ( v ) => {
		const c = v / 255;
		return c <= 0.03928 ? c / 12.92 : ( ( c + 0.055 ) / 1.055 ) ** 2.4;
	};
	return (
		0.2126 * channel( r ) + 0.7152 * channel( g ) + 0.0722 * channel( b )
	);
}

/**
 * WCAG contrast ratio of two colors.
 *
 * @param {string} a A color.
 * @param {string} b Another.
 * @return {number} The ratio (1–21).
 */
export function contrast( a, b ) {
	const [ light, dark ] = [ luminance( a ), luminance( b ) ].sort(
		( x, y ) => y - x
	);
	return ( light + 0.05 ) / ( dark + 0.05 );
}

/**
 * The color, mixed towards white (on a dark surface) or black (on a light one) until it reaches a contrast ratio
 * with the surface: the accent as text or as a chart line in dark mode.
 *
 * @param {string} color   The color.
 * @param {string} surface The background.
 * @param {number} ratio   The contrast wanted (4.5 for text, 3 for graphics).
 * @return {string} The hex color.
 */
export function withContrast( color, surface, ratio ) {
	const towards = luminance( surface ) < 0.5 ? '#ffffff' : '#000000';
	for ( let weight = 0; weight <= 1; weight += 0.05 ) {
		const candidate = mix( color, towards, weight );
		if ( contrast( candidate, surface ) >= ratio ) {
			return candidate;
		}
	}
	return towards;
}

/**
 * The accent and its two darker shades, from what wp-admin exposes, else from a measured primary button.
 *
 * @param {Document} [doc] The document (default: the page's).
 * @return {{main: string, darker10: string, darker20: string}} Hex colors.
 */
export function readAdminColor( doc = globalThis.document ) {
	const body = doc?.body;
	if ( ! body ) {
		return accentShades( DEFAULT_ACCENT );
	}
	const view = doc.defaultView || globalThis;
	const style = view.getComputedStyle( body );
	const variable = ( name ) =>
		parseColor( style.getPropertyValue( name ).trim() );
	const main = variable( '--wp-admin-theme-color' );
	if ( main ) {
		const darker10 = variable( '--wp-admin-theme-color-darker-10' );
		const darker20 = variable( '--wp-admin-theme-color-darker-20' );
		const hex = toHex( main );
		return {
			main: hex,
			darker10: darker10 ? toHex( darker10 ) : darken( hex, 0.05 ),
			darker20: darker20 ? toHex( darker20 ) : darken( hex, 0.1 ),
		};
	}
	return accentShades( measureButton( doc ) || DEFAULT_ACCENT );
}

/**
 * The accent and the shades WordPress derives from it.
 *
 * @param {string} main The accent.
 * @return {{main: string, darker10: string, darker20: string}} Hex colors.
 */
export function accentShades( main ) {
	const hex = toHex( parseColor( main ) );
	return {
		main: hex,
		darker10: darken( hex, 0.05 ),
		darker20: darken( hex, 0.1 ),
	};
}

/**
 * The background of core's primary button on this page, if it has one (wp-admin's buttons.css and scheme).
 *
 * @param {Document} doc The document.
 * @return {?string} The hex color.
 */
function measureButton( doc ) {
	const probe = doc.createElement( 'button' );
	probe.type = 'button';
	probe.className = 'button button-primary';
	probe.setAttribute( 'aria-hidden', 'true' );
	probe.tabIndex = -1;
	probe.style.cssText = 'position:absolute;visibility:hidden;left:-9999px';
	doc.body.appendChild( probe );
	const view = doc.defaultView || globalThis;
	const color = parseColor( view.getComputedStyle( probe ).backgroundColor );
	probe.remove();
	return color && color.a > 0.5 ? toHex( color ) : null;
}
