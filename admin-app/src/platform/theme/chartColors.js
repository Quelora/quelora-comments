/**
 * The charts' series colors (decision D79): the first series of a chart takes the admin color scheme's accent, the
 * second the WordPress color farthest in hue from it (so the pair stays apart whatever the scheme), the rest
 * WordPress's palette in a fixed order. In dark mode each color is lightened until it reads on the panel (3:1).
 *
 * The dashboard's pairs keep their roles: likes and shares are the accent pair, comments and replies WordPress's
 * green and purple.
 *
 * SPDX-License-Identifier: MIT
 */
import { contrast, hueOf, withContrast } from './adminColor';
import { CHART_PALETTE } from './wpTokens';

/**
 * Circular distance between two hues.
 *
 * @param {number} a A hue (0–360).
 * @param {number} b Another.
 * @return {number} The distance (0–180).
 */
function hueDistance( a, b ) {
	const d = Math.abs( a - b ) % 360;
	return d > 180 ? 360 - d : d;
}

/**
 * The colors of the charts.
 *
 * @param {string} accent  The accent.
 * @param {string} surface The panel the charts are drawn on.
 * @return {{likes: string, shares: string, comments: string, replies: string, series: string[]}} Hex colors;
 *                                                                                                  `series` has five.
 */
export function chartColors( accent, surface ) {
	const hue = hueOf( accent );
	const partner = CHART_PALETTE.reduce( ( best, color ) =>
		hueDistance( hueOf( color ), hue ) > hueDistance( hueOf( best ), hue )
			? color
			: best
	);
	const rest = CHART_PALETTE.filter(
		( color ) =>
			color !== partner && hueDistance( hueOf( color ), hue ) >= 30
	);
	const readable = ( color ) =>
		contrast( color, surface ) >= 3
			? color
			: withContrast( color, surface, 3 );
	const series = [ accent, partner, ...rest ].slice( 0, 5 ).map( readable );
	while ( series.length < 5 ) {
		series.push( readable( CHART_PALETTE[ series.length ] ) );
	}
	return {
		likes: series[ 0 ],
		shares: series[ 1 ],
		comments: readable( CHART_PALETTE[ 0 ] ),
		replies: readable( CHART_PALETTE[ 1 ] ),
		series,
	};
}
