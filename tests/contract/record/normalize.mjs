/**
 * Masks volatile values in a recorded response body so fixtures are stable across runs.
 *
 * JavaScript twin of tests/contract/Harness/Normalizer.php: both must produce identical output, which
 * tests/contract/normalizer-vectors.json pins (verify-normalizer.mjs here, NormalizerTest.php in PHP).
 * Placeholders are numbered per body in order of first appearance, visiting object keys in sorted order (the output keeps the original
 * order), so related ids keep one placeholder and the order in which a server emits keys does not matter.
 */

const VOLATILE_KEYS = new Set( [
	'timestamp',
	'uptime',
	'iat',
	'exp',
	'expires_in',
	'expiresIn',
	'retryAfter',
] );
const ISO_DATE =
	/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})$/;
const JWT = /^eyJ[\w-]+\.[\w-]+\.[\w-]+$/;
const AES_CBC = /^[0-9a-f]{32}:[0-9a-f]+$/i;
const DATE_ONLY = /^\d{4}-\d{2}-\d{2}$/;
const BCRYPT = /^\$2[aby]\$\d{2}\$[./A-Za-z0-9]{53}$/;
const EPOCH_MS = /(?<![0-9])1\d{12}(?![0-9])/g;
const HEX_64 = /\b[0-9a-f]{64}\b/gi;
const OBJECT_ID = /\b[0-9a-f]{24}\b/gi;

/**
 * Builds a normalizer for one body.
 *
 * @param {Record<string, string|undefined>} context Run variables; FIXTURE_EMAIL, RUN and CID are masked where they
 *                                                   appear (plus FIXTURE_EMAIL_2 for the second fixture user).
 * @return {(value: unknown) => unknown} Returns a normalized copy of a decoded JSON value.
 */
export function makeNormalizer( context = {} ) {
	const tags = { oid: new Map(), hex: new Map() };
	const tag = ( kind, value ) => {
		const map = tags[ kind ];
		const key = value.toLowerCase();
		if ( ! map.has( key ) ) {
			map.set( key, `<${ kind }:${ map.size + 1 }>` );
		}
		return map.get( key );
	};

	// A literal can contain another (the fixture e-mail contains the RUN id): replace the longer one first.
	const literals = [
		[ context.FIXTURE_EMAIL, '<fixture-email>' ],
		[ context.FIXTURE_EMAIL_2, '<fixture-email-2>' ],
		[ context.RUN, '<run>' ],
		[ context.CID, '<cid>' ],
	]
		.filter(
			( [ literal ] ) => typeof literal === 'string' && literal !== ''
		)
		.sort( ( a, b ) => b[ 0 ].length - a[ 0 ].length );

	const isVolatile = ( key ) => key !== null && VOLATILE_KEYS.has( key );

	const normalizeString = ( value, key ) => {
		if ( isVolatile( key ) ) {
			return '<volatile>';
		}
		if ( JWT.test( value ) ) {
			return '<jwt>';
		}
		if ( ISO_DATE.test( value ) ) {
			return '<datetime>';
		}
		if ( AES_CBC.test( value ) ) {
			return '<aes-cbc>';
		}
		if ( DATE_ONLY.test( value ) ) {
			return '<date>';
		}
		if ( BCRYPT.test( value ) ) {
			return '<bcrypt>';
		}
		let result = value;
		for ( const [ literal, placeholder ] of literals ) {
			result = result.split( literal ).join( placeholder );
		}
		result = result.replace( HEX_64, ( match ) => tag( 'hex', match ) );
		result = result.replace( OBJECT_ID, ( match ) => tag( 'oid', match ) );
		// Millisecond timestamps embedded in generated names (upload file names, job ids). Ids are tagged first:
		// an ObjectId's hex can hold thirteen decimal digits in a row.
		return result.replace( EPOCH_MS, '<epoch-ms>' );
	};

	const walk = ( value, key ) => {
		if ( Array.isArray( value ) ) {
			return value.map( ( item ) => walk( item, key ) );
		}
		if ( value !== null && typeof value === 'object' ) {
			// Keys are ASCII, so sort() (UTF-16 code units) matches PHP's sort(SORT_STRING) (bytes).
			const names = Object.keys( value );
			const normalized = new Map(
				[ ...names ]
					.sort()
					.map( ( name ) => [ name, walk( value[ name ], name ) ] )
			);
			return Object.fromEntries(
				names.map( ( name ) => [ name, normalized.get( name ) ] )
			);
		}
		if ( typeof value === 'number' && isVolatile( key ) ) {
			return '<number>';
		}
		if ( typeof value === 'string' ) {
			return normalizeString( value, key );
		}
		return value;
	};

	return ( value ) => walk( value, null );
}
