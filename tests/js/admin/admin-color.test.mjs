/**
 * The admin color scheme in the app's theme (decision D79): how the accent is read from wp-admin
 * (admin-app/src/platform/theme/adminColor.js) and the charts' series colors built from it
 * (admin-app/src/platform/theme/chartColors.js).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';

const {
	DEFAULT_ACCENT,
	contrast,
	darken,
	hueOf,
	parseColor,
	readAdminColor,
	toHex,
	withContrast,
} = await import( '../../../admin-app/src/platform/theme/adminColor.js' );
const { chartColors } =
	await import( '../../../admin-app/src/platform/theme/chartColors.js' );

/**
 * A document whose body has the given CSS variables and whose primary buttons have the given background.
 *
 * @param {Object<string, string>} variables CSS variable → value.
 * @param {string}                 button    The background of `.button-primary`.
 * @return {Object} Enough of a document for readAdminColor.
 */
function fakeDocument( variables, button = 'rgba(0, 0, 0, 0)' ) {
	const body = {
		appendChild: () => {},
	};
	return {
		body,
		createElement: () => ( {
			style: {},
			setAttribute: () => {},
			remove: () => {},
		} ),
		defaultView: {
			getComputedStyle: ( element ) =>
				element === body
					? { getPropertyValue: ( name ) => variables[ name ] || '' }
					: { backgroundColor: button },
		},
	};
}

test( 'colors are parsed from hex and rgb() and written as hex', () => {
	assert.deepEqual( parseColor( '#3858e9' ), {
		r: 56,
		g: 88,
		b: 233,
		a: 1,
	} );
	assert.equal( toHex( parseColor( 'rgb(56, 88, 233)' ) ), '#3858e9' );
	assert.equal( parseColor( 'not a color' ), null );
} );

test( 'darken matches the shades WordPress derives from the scheme color', () => {
	// wp-base-styles/admin-schemes.css, Modern: --wp-admin-theme-color-darker-10 and -20.
	assert.equal( darken( '#3858e9', 0.05 ), '#2145e6' );
	assert.equal( darken( '#3858e9', 0.1 ), '#183ad6' );
} );

test( 'the accent comes from the scheme variables when wp-admin has them', () => {
	assert.deepEqual(
		readAdminColor(
			fakeDocument( {
				'--wp-admin-theme-color': '#567958',
				'--wp-admin-theme-color-darker-10': 'rgb(74, 104, 76)',
				'--wp-admin-theme-color-darker-20': '#3e5840',
			} )
		),
		{ main: '#567958', darker10: '#4a684c', darker20: '#3e5840' }
	);
} );

test( "the accent falls back to a primary button's color, then to the default", () => {
	assert.equal(
		readAdminColor( fakeDocument( {}, 'rgb(98, 124, 131)' ) ).main,
		'#627c83'
	);
	assert.equal( readAdminColor( fakeDocument( {} ) ).main, DEFAULT_ACCENT );
	assert.equal( readAdminColor( {} ).main, DEFAULT_ACCENT );
} );

test( 'withContrast lightens or darkens a color until it reads on a surface', () => {
	assert.equal( contrast( '#000000', '#ffffff' ), 21 );
	const onDark = withContrast( '#3858e9', '#2c2c2c', 4.5 );
	assert.ok( contrast( onDark, '#2c2c2c' ) >= 4.5 );
	const onLight = withContrast( '#f0b849', '#ffffff', 3 );
	assert.ok( contrast( onLight, '#ffffff' ) >= 3 );
} );

test( 'the charts lead with the accent and pair it with a distant hue', () => {
	const colors = chartColors( '#3858e9', '#ffffff' );
	assert.equal( colors.likes, '#3858e9' );
	assert.equal( colors.series.length, 5 );
	assert.equal( new Set( colors.series ).size, 5 );
	const distance = Math.abs( hueOf( colors.shares ) - hueOf( colors.likes ) );
	assert.ok( Math.min( distance, 360 - distance ) >= 90 );
	assert.deepEqual(
		[ colors.comments, colors.replies ],
		[ '#008a20', '#7b4fc4' ]
	);
} );

test( 'every chart color reads on the dark panel', () => {
	const colors = chartColors( '#567958', '#2c2c2c' );
	for ( const color of [
		colors.likes,
		colors.shares,
		colors.comments,
		colors.replies,
		...colors.series,
	] ) {
		assert.ok( contrast( color, '#2c2c2c' ) >= 3, color );
	}
} );
