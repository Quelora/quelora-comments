/**
 * The jobs screen's logic (specs/admin-ui-porting.md T18; admin-app/src/components/Jobs/jobList.js, api/jobs.js):
 * the run's cell texts and status colours, the parameters of a job with a `configSchema`, and the requests J1–J4.
 */
import { beforeEach, test } from 'node:test';
import assert from 'node:assert/strict';

process.env.TZ = 'UTC';

const ORIGIN = 'http://example.test';

// The app's HTTP client reads the page's URL and the bootstrap object when it loads.
globalThis.location = {
	href: `${ ORIGIN }/wp-admin/admin.php?page=quelora-comments`,
};
globalThis.window = {
	QueloraCommentsAdmin: {
		restRoot: '/wp-json/quelora/v1/admin/',
		nonce: 'abc123',
	},
};

const {
	DEFAULT_LOG_LIMIT,
	EMPTY,
	errorMessage,
	formatDate,
	formatDuration,
	formatMetadata,
	getParamValue,
	hasParams,
	LOG_PAGE_SIZES,
	LOG_STATUSES,
	schemaSections,
	setParamValue,
	statusColor,
} = await import( '../../../admin-app/src/components/Jobs/jobList.js' );
const { getJobLogs, getJobs, triggerJob, updateJob } =
	await import( '../../../admin-app/src/api/jobs.js' );

/** Requests sent through the app's HTTP client: `{ url, method, body }`. */
let sent = [];

beforeEach( () => {
	sent = [];
	globalThis.fetch = async ( url, init ) => {
		sent.push( {
			url: new URL( url ),
			method: init.method,
			body: init.body ? JSON.parse( init.body ) : undefined,
		} );
		return new Response( JSON.stringify( { success: true } ), {
			status: 200,
			headers: { 'Content-Type': 'application/json' },
		} );
	};
} );

test( 'durations show milliseconds under a second and seconds from there', () => {
	assert.equal( formatDuration( 0, 'ms' ), '0 ms' );
	assert.equal( formatDuration( 999, 'ms' ), '999 ms' );
	assert.equal( formatDuration( 1000, 'ms' ), '1.00 s' );
	assert.equal( formatDuration( 61_234, 'ms' ), '61.23 s' );
	assert.equal( formatDuration( null, 'ms' ), EMPTY );
	assert.equal( formatDuration( undefined, 'ms' ), EMPTY );
	assert.equal( formatDuration( 'soon', 'ms' ), EMPTY );
} );

test( 'dates show in the browser locale, a missing or invalid one as a dash', () => {
	const date = '2026-12-07T09:30:00.000Z';
	assert.equal( formatDate( date ), new Date( date ).toLocaleString() );
	assert.equal( formatDate( null ), EMPTY );
	assert.equal( formatDate( '' ), EMPTY );
	assert.equal( formatDate( 'not a date' ), EMPTY );
} );

test( 'the output lists the set metadata', () => {
	assert.equal(
		formatMetadata( { attempts: 2, manual: true, skipped: null } ),
		'attempts: 2 · manual: true'
	);
	assert.equal( formatMetadata( {} ), '' );
	assert.equal( formatMetadata( null ), '' );
	assert.equal( formatMetadata( 'text' ), '' );
} );

test( 'the error shows its message, whatever its shape', () => {
	assert.equal( errorMessage( { message: 'Boom', stack: '' } ), 'Boom' );
	assert.equal( errorMessage( 'Plain' ), 'Plain' );
	assert.equal( errorMessage( null ), '' );
	assert.equal( errorMessage( { code: 1 } ), '' );
} );

test( 'statuses take their colour, unknown ones the default', () => {
	assert.deepEqual( LOG_STATUSES, [ 'success', 'failed', 'running' ] );
	assert.deepEqual( LOG_STATUSES.map( statusColor ), [
		'success',
		'error',
		'info',
	] );
	assert.equal( statusColor( 'pending' ), 'default' );
	assert.equal( statusColor( undefined ), 'default' );
} );

test( 'parameters read and write dotted keys without changing the given object', () => {
	const params = { suggestionLimit: 20, weights: { geoExact: 10 } };

	assert.equal( getParamValue( params, 'suggestionLimit' ), 20 );
	assert.equal( getParamValue( params, 'weights.geoExact' ), 10 );
	assert.equal( getParamValue( params, 'weights.geoNear' ), undefined );
	assert.equal( getParamValue( {}, 'weights.geoNear' ), undefined );

	const changed = setParamValue( params, 'weights.geoNear', 5 );
	assert.deepEqual( changed, {
		suggestionLimit: 20,
		weights: { geoExact: 10, geoNear: 5 },
	} );
	assert.deepEqual( params, {
		suggestionLimit: 20,
		weights: { geoExact: 10 },
	} );
	assert.deepEqual( setParamValue( {}, 'maxAgeDays', 7 ), { maxAgeDays: 7 } );
	assert.deepEqual( setParamValue( {}, 'weights.verified', 1 ), {
		weights: { verified: 1 },
	} );
} );

test( 'the parameters form groups the schema by section in order, and shows only for a schema', () => {
	const schema = [
		{ key: 'a', section: 'general' },
		{ key: 'weights.b', section: 'weights' },
		{ key: 'c', section: 'general' },
	];

	assert.deepEqual(
		schemaSections( schema ).map( ( [ section, fields ] ) => [
			section,
			fields.map( ( field ) => field.key ),
		] ),
		[
			[ 'general', [ 'a', 'c' ] ],
			[ 'weights', [ 'weights.b' ] ],
		]
	);
	assert.deepEqual( schemaSections( null ), [] );
	assert.equal( hasParams( { configSchema: schema } ), true );
	assert.equal( hasParams( { configSchema: [] } ), false );
	assert.equal( hasParams( { configSchema: null } ), false );
} );

test( 'the requests follow J1–J4', async () => {
	await getJobs();
	await updateJob( 'activity-purge', { enabled: false } );
	await triggerJob( 'activity-purge' );
	await getJobLogs();
	await getJobLogs( {
		jobName: 'activity-purge',
		status: 'failed',
		page: 2,
		limit: 25,
	} );

	assert.deepEqual(
		sent.map( ( request ) => [ request.method, request.url.pathname ] ),
		[
			[ 'GET', '/wp-json/quelora/v1/admin/jobs' ],
			[ 'PATCH', '/wp-json/quelora/v1/admin/jobs/activity-purge' ],
			[ 'POST', '/wp-json/quelora/v1/admin/jobs/activity-purge/trigger' ],
			[ 'GET', '/wp-json/quelora/v1/admin/jobs/logs' ],
			[ 'GET', '/wp-json/quelora/v1/admin/jobs/logs' ],
		]
	);
	assert.deepEqual( sent[ 1 ].body, { enabled: false } );
	assert.deepEqual( Object.fromEntries( sent[ 3 ].url.searchParams ), {
		page: '1',
		limit: String( DEFAULT_LOG_LIMIT ),
	} );
	assert.deepEqual( Object.fromEntries( sent[ 4 ].url.searchParams ), {
		page: '2',
		limit: '25',
		jobName: 'activity-purge',
		status: 'failed',
	} );
	assert.ok( LOG_PAGE_SIZES.includes( DEFAULT_LOG_LIMIT ) );
} );
