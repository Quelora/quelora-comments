/**
 * The users screen's logic (specs/admin-ui-porting.md T15; admin-app/src/components/User/userList.js, api/users.js):
 * the search filter, the facts of a row, the statistics' range, chart and polling, and the requests of the list,
 * the statistics and the comments.
 */
import { afterEach, beforeEach, test } from 'node:test';
import assert from 'node:assert/strict';
import { renderHook } from './support/react-hooks.mjs';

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
	COMMENTS_TAB,
	MAX_SEARCH_LENGTH,
	STATS_TAB,
	USERS_LIST,
	USER_SORTS,
	cleanTextInput,
	defaultStatsRange,
	pollsStats,
	statsChartData,
	userFacts,
} = await import( '../../../admin-app/src/components/User/userList.js' );
const { getCommentsListByUser, getUserCommentStats, getUsersByClient } =
	await import( '../../../admin-app/src/api/users.js' );
const { default: usePaginatedList } =
	await import( '../../../admin-app/src/hooks/usePaginatedList.js' );

/**
 * Lets pending promise callbacks run.
 */
const settle = () => new Promise( ( resolve ) => setImmediate( resolve ) );

/** Requests sent through the app's HTTP client: `{ url, method }`. */
let sent = [];
/** The next answer: `{ status, body }`. */
let answer;

beforeEach( () => {
	sent = [];
	answer = { status: 200, body: { success: true } };
	globalThis.fetch = async ( url, init ) => {
		sent.push( { url: new URL( url ), method: init.method } );
		return new Response( JSON.stringify( answer.body ), {
			status: answer.status,
			headers: { 'Content-Type': 'application/json' },
		} );
	};
} );

afterEach( () => {
	delete globalThis.fetch;
} );

const AUTHOR = 'e'.repeat( 64 );

test( 'the search keeps letters and digits of every script, at most 30', () => {
	assert.equal( cleanTextInput( '  <b>Ana</b>!  ' ), 'bAnab' );
	assert.equal( cleanTextInput( 'José-María 2' ), 'José-María 2' );
	assert.equal( cleanTextInput( 'Иван' ), 'Иван' );
	assert.equal( cleanTextInput( 'محمد' ), 'محمد' );
	assert.equal( cleanTextInput( '田中' ), '田中' );
	assert.equal( cleanTextInput( 'अनिल' ), 'अनिल' );
	assert.equal( cleanTextInput( '%_' ), '' );
	assert.equal( cleanTextInput( null ), '' );
	assert.equal(
		cleanTextInput( 'a'.repeat( 40 ) ).length,
		MAX_SEARCH_LENGTH
	);
} );

test( 'a row shows the names as given, without location', () => {
	assert.deepEqual(
		userFacts(
			{
				name: '<b>x</b>',
				given_name: '<i>Ana</i>',
				family_name: 'Ruiz',
				isBanned: true,
				location: null,
			},
			'Anonymous'
		),
		{
			displayName: '<b>x</b>',
			fullName: '<i>Ana</i> Ruiz',
			initial: '<',
			geo: '--',
			isBanned: true,
		}
	);
	const bare = userFacts( { name: '' }, 'Anonymous' );
	assert.equal( bare.displayName, 'Anonymous' );
	assert.equal( bare.fullName, '' );
	assert.equal( bare.initial, 'U' );
	assert.equal( bare.isBanned, false );
	assert.equal(
		userFacts(
			{ name: 'a', location: { city: 'Lima', countryCode: 'PE' } },
			''
		).geo,
		'Lima / PE'
	);
} );

test( 'the list asks the site’s profiles, newest first, with the chosen sort', async () => {
	assert.deepEqual(
		USER_SORTS.map( ( sort ) => sort.value ),
		[ 'created_at', 'name', 'commentsCount', 'likesCount' ]
	);
	answer.body = {
		success: true,
		data: {
			users: [ { _id: 'p1', name: 'one' } ],
			pagination: { totalItems: 21 },
		},
	};
	const list = renderHook( () =>
		usePaginatedList( getUsersByClient, null, USERS_LIST )
	);
	await settle();

	assert.equal(
		sent[ 0 ].url.pathname,
		'/wp-json/quelora/v1/admin/client/users'
	);
	assert.deepEqual( Object.fromEntries( sent[ 0 ].url.searchParams ), {
		cid: 'local',
		search: '',
		page: '1',
		limit: '10',
		sort: 'created_at',
		order: 'desc',
	} );
	assert.deepEqual( list.result.current.data, [
		{ _id: 'p1', name: 'one' },
	] );
	assert.equal( list.result.current.pagination.total, 21 );

	// The original's API function dropped these, so the sort controls did nothing.
	list.result.current.handleSortChange( 'commentsCount' );
	await settle();
	assert.equal(
		sent.at( -1 ).url.searchParams.get( 'sort' ),
		'commentsCount'
	);
	list.result.current.handleOrderToggle();
	await settle();
	assert.equal( sent.at( -1 ).url.searchParams.get( 'order' ), 'asc' );
	list.unmount();
} );

test( 'the statistics cover the last 30 days by default', () => {
	const now = new Date( 2026, 11, 7, 15, 30 );
	const { dateFrom, dateTo } = defaultStatsRange( now );

	assert.equal( dateFrom.getTime(), new Date( 2026, 10, 7 ).getTime() );
	assert.equal(
		dateTo.getTime(),
		new Date( 2026, 11, 7, 23, 59, 59, 999 ).getTime()
	);
	assert.equal( now.getHours(), 15, 'The current time is left as it was.' );
} );

test( 'the chart shows U2’s UTC days, and a single day as a line', () => {
	const asUtcDay = ( date ) => date.toISOString().slice( 0, 10 );

	assert.deepEqual(
		statsChartData(
			[
				{ count: 2, date: '2026-12-01' },
				{ count: 5, date: '2026-12-03' },
			],
			asUtcDay
		),
		[
			{ date: '2026-12-01', count: 2 },
			{ date: '2026-12-03', count: 5 },
		]
	);
	assert.deepEqual(
		statsChartData( [ { count: 4, date: '2026-12-05' } ], asUtcDay ),
		[
			{ date: '2026-12-05', count: 4 },
			{ date: ' ', count: 4 },
		]
	);
	assert.deepEqual( statsChartData( undefined, asUtcDay ), [] );
} );

test( 'the statistics poll only in real-time mode, on their open tab', () => {
	assert.equal(
		pollsStats( { realTime: true, open: true, tab: STATS_TAB } ),
		true
	);
	assert.equal(
		pollsStats( { realTime: false, open: true, tab: STATS_TAB } ),
		false
	);
	assert.equal(
		pollsStats( { realTime: true, open: false, tab: STATS_TAB } ),
		false
	);
	assert.equal(
		pollsStats( { realTime: true, open: true, tab: COMMENTS_TAB } ),
		false
	);
} );

test( 'the statistics and the comments name the site and throw the API’s message', async () => {
	answer.body = { success: true, data: { stats: {} } };
	await getUserCommentStats( AUTHOR, 'ignored', {
		dateFrom: new Date( Date.UTC( 2026, 10, 7 ) ),
		dateTo: new Date( Date.UTC( 2026, 11, 7, 23, 59, 59, 999 ) ),
	} );
	await getUserCommentStats( AUTHOR, 'ignored' );
	await getCommentsListByUser( AUTHOR, 'ignored', {
		page: 2,
		limit: 10,
		search: 'hi',
	} );

	const path = ( request ) =>
		request.url.pathname.replace( '/wp-json/quelora/v1/admin', '' );
	assert.equal( path( sent[ 0 ] ), `/client/users/${ AUTHOR }/stats` );
	assert.deepEqual( Object.fromEntries( sent[ 0 ].url.searchParams ), {
		cid: 'local',
		dateFrom: '2026-11-07T00:00:00.000Z',
		dateTo: '2026-12-07T23:59:59.999Z',
	} );
	assert.deepEqual( Object.fromEntries( sent[ 1 ].url.searchParams ), {
		cid: 'local',
	} );
	assert.equal(
		path( sent[ 2 ] ),
		`/client/users/${ AUTHOR }/comments-list`
	);
	assert.deepEqual( Object.fromEntries( sent[ 2 ].url.searchParams ), {
		page: '2',
		limit: '10',
		search: 'hi',
		cid: 'local',
	} );

	answer = {
		status: 404,
		body: { success: false, error: 'Profile not found' },
	};
	await assert.rejects(
		getCommentsListByUser( 'nobody', null ),
		( error ) => {
			assert.equal( error, 'Profile not found' );
			return true;
		}
	);
} );
