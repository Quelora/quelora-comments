/**
 * The statistics screens' logic (specs/admin-ui-porting.md T16, T17; admin-app/src/components/Dashboard/statsData.js,
 * api/stats.js, hooks/useDashboardStats.js): default ranges and sections, the dashboard's chart points and
 * time-of-day breakdown, the post comparison chart, the token charts, the requests and their local hours, and the
 * dashboard's refresh in real-time mode only (decision D59).
 *
 * The browser's time zone is Tokyo (UTC+9), east of UTC, where the original's one-day chart showed the wrong day.
 */
import { afterEach, beforeEach, mock, test } from 'node:test';
import assert from 'node:assert/strict';
import { renderHook } from './support/react-hooks.mjs';

process.env.TZ = 'Asia/Tokyo';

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
	ANALYTICS_SECTIONS,
	MAX_COMPARED,
	analyticsSection,
	axisFormat,
	axisLabel,
	comparedAfterLoad,
	dashboardChartData,
	lastDaysRange,
	localDay,
	nextSort,
	periodOf,
	postBreakdown,
	postChartData,
	postYDomain,
	shortDay,
	taskSlices,
	toggleCompared,
	tokenChartData,
} = await import( '../../../admin-app/src/components/Dashboard/statsData.js' );
const {
	fetchModerationAnalytics,
	fetchPostAnalytics,
	fetchPostListStats,
	fetchStats,
} = await import( '../../../admin-app/src/api/stats.js' );
const { default: useDashboardStats } =
	await import( '../../../admin-app/src/hooks/useDashboardStats.js' );

/** 2026-12-07 05:30 in Tokyo (2026-12-06 20:30 UTC). */
const NOW = new Date( 2026, 11, 7, 5, 30 );

/**
 * Lets pending promise callbacks run.
 */
const settle = () => new Promise( ( resolve ) => setImmediate( resolve ) );

/** Requests sent through the app's HTTP client. */
let sent = [];
/** The next answer's body. */
let answer;

beforeEach( () => {
	sent = [];
	answer = { success: true };
	globalThis.fetch = async ( url ) => {
		sent.push( new URL( url ) );
		return new Response( JSON.stringify( answer ), {
			status: 200,
			headers: { 'Content-Type': 'application/json' },
		} );
	};
} );

afterEach( () => {
	delete globalThis.fetch;
} );

/**
 * An hour of T1 or T3.
 *
 * @param {string} dateHour `YYYY-MM-DD HH`.
 * @param {Object} counts   Some of the four counts.
 * @return {Object} The hour.
 */
const hour = ( dateHour, counts = {} ) => ( {
	dateHour,
	likesAdded: 0,
	likesRemoved: 0,
	sharesAdded: 0,
	commentsAdded: 0,
	repliesAdded: 0,
	...counts,
} );

test( 'the default ranges run from the start of the first day to the end of today, local time', () => {
	assert.equal( NOW.toISOString(), '2026-12-06T20:30:00.000Z' );

	const today = lastDaysRange( 0, NOW );
	assert.equal( today.dateFrom.toISOString(), '2026-12-06T15:00:00.000Z' );
	assert.equal( today.dateTo.toISOString(), '2026-12-07T14:59:59.999Z' );
	assert.equal(
		lastDaysRange( 30, NOW ).dateFrom.toISOString(),
		'2026-11-06T15:00:00.000Z'
	);
	assert.equal( localDay( NOW ), '2026-12-07' );
} );

test( 'the analytics tab opens post analytics unless the moderation section is asked for', () => {
	assert.deepEqual( ANALYTICS_SECTIONS, [ 'posts', 'moderation' ] );
	assert.equal( analyticsSection( undefined ), 'posts' );
	assert.equal( analyticsSection( 'geo' ), 'posts' );
	assert.equal( analyticsSection( 'moderation' ), 'moderation' );
} );

test( 'the charts group a day by hour, two days by hour with the day, longer ranges by day', () => {
	const from = new Date( 2026, 11, 1 );
	const at = ( hours ) => new Date( from.getTime() + hours * 3600000 );

	assert.equal( axisFormat( { dateFrom: null, dateTo: null } ), 'hour' );
	assert.equal( axisFormat( { dateFrom: from, dateTo: at( 24 ) } ), 'hour' );
	assert.equal(
		axisFormat( { dateFrom: from, dateTo: at( 48 ) } ),
		'hourWithDay'
	);
	assert.equal( axisFormat( { dateFrom: from, dateTo: at( 49 ) } ), 'day' );
	assert.equal( axisLabel( '2026-12-04', 'day' ), '12-04' );
	assert.equal( axisLabel( '04 10:00', 'hourWithDay' ), '04 10:00' );
	assert.deepEqual( [ 0, 5, 6, 11, 12, 17, 18, 23 ].map( periodOf ), [
		'earlymorning',
		'earlymorning',
		'morning',
		'morning',
		'afternoon',
		'afternoon',
		'evening',
		'evening',
	] );
} );

test( 'today’s chart shows each hour of the local day up to now, east of UTC too', () => {
	const { chartData, timeBreakdown } = dashboardChartData(
		[
			hour( '2026-12-06 23', { likesAdded: 9 } ),
			hour( '2026-12-07 03', { likesAdded: 2, commentsAdded: 1 } ),
			hour( '2026-12-07 04', { sharesAdded: 1, repliesAdded: 3 } ),
		],
		lastDaysRange( 0, NOW ),
		NOW
	);

	assert.deepEqual(
		chartData.map( ( point ) => point.hour ),
		[ '00:00', '01:00', '02:00', '03:00', '04:00', '05:00' ]
	);
	assert.deepEqual( chartData[ 3 ], {
		hour: '03:00',
		likes: 2,
		shares: 0,
		comments: 1,
		replies: 0,
		fullDate: '2026-12-07 03',
	} );
	assert.equal( chartData[ 0 ].likes, 0, 'The day before is left out.' );
	assert.equal( chartData[ 0 ].fullDate, '2026-12-06T15:00:00.000Z' );
	assert.deepEqual( timeBreakdown.earlymorning, {
		likes: '100.0',
		shares: '100.0',
		comments: '100.0',
		replies: '100.0',
		hours: 2,
	} );
	assert.deepEqual( timeBreakdown.evening, {
		likes: '0.0',
		shares: '0.0',
		comments: '0.0',
		replies: '0.0',
		hours: 0,
	} );
} );

test( 'a past day’s chart has its 24 hours', () => {
	const yesterday = new Date( 2026, 11, 6 );
	const end = new Date( 2026, 11, 6, 23, 59, 59, 999 );

	const { chartData } = dashboardChartData(
		[ hour( '2026-12-06 23', { likesAdded: 9 } ) ],
		{ dateFrom: yesterday, dateTo: end },
		NOW
	);

	assert.equal( chartData.length, 24 );
	assert.equal( chartData[ 23 ].likes, 9 );
} );

test( 'two days chart each hour with its day, and the breakdown reads the real hours', () => {
	const { chartData, timeBreakdown } = dashboardChartData(
		[
			hour( '2026-12-05 04', { commentsAdded: 1 } ),
			hour( '2026-12-06 19', { commentsAdded: 3 } ),
		],
		{ dateFrom: new Date( 2026, 11, 5 ), dateTo: new Date( 2026, 11, 7 ) },
		NOW
	);

	assert.deepEqual(
		chartData.map( ( point ) => [ point.hour, point.comments ] ),
		[
			[ '05 04:00', 1 ],
			[ '06 19:00', 3 ],
		]
	);
	assert.equal( timeBreakdown.earlymorning.comments, '25.0' );
	assert.equal( timeBreakdown.evening.comments, '75.0' );
	assert.equal( timeBreakdown.earlymorning.likes, 0 );
} );

test( 'longer ranges chart one point per day, adding up its hours', () => {
	const { chartData, timeBreakdown } = dashboardChartData(
		[
			hour( '2026-12-01 08', { likesAdded: 1, sharesAdded: 1 } ),
			hour( '2026-12-01 14', { likesAdded: 2, repliesAdded: 1 } ),
			hour( '2026-12-03 20', { commentsAdded: 4 } ),
		],
		lastDaysRange( 7, NOW ),
		NOW
	);

	assert.deepEqual( chartData, [
		{ hour: '2026-12-01', likes: 3, shares: 1, comments: 0, replies: 1 },
		{ hour: '2026-12-03', likes: 0, shares: 0, comments: 4, replies: 0 },
	] );
	assert.equal( timeBreakdown.morning.likes, '33.3' );
	assert.equal( timeBreakdown.afternoon.likes, '66.7' );
	assert.equal( timeBreakdown.evening.comments, '100.0' );
	assert.deepEqual( dashboardChartData( undefined, lastDaysRange( 7 ) ), {
		chartData: [],
		timeBreakdown: dashboardChartData( [], lastDaysRange( 7 ) )
			.timeBreakdown,
	} );
} );

test( 'the post chart has a line per compared post for the chosen metric, without made-up data', () => {
	const analyzed = {
		aaa: {
			postStatsByHour: [
				hour( '2026-12-02 10', { likesAdded: 2, commentsAdded: 1 } ),
				hour( '2026-12-01 22', { sharesAdded: 1 } ),
			],
		},
		bbb: {
			postStatsByHour: [ hour( '2026-12-02 10', { likesAdded: 5 } ) ],
		},
		ccc: { postStatsByHour: [] },
	};
	const titles = { aaa: 'First', bbb: 'Second' };
	const day = ( value ) => `[${ value }]`;

	assert.deepEqual( postChartData( analyzed, titles, 'total', day ), [
		{
			key: '2026-12-01 22',
			label: '[2026-12-01] 22h',
			date: '2026-12-01',
			hour: '22',
			aaa: 1,
			aaa_title: 'First',
		},
		{
			key: '2026-12-02 10',
			label: '[2026-12-02] 10h',
			date: '2026-12-02',
			hour: '10',
			aaa: 3,
			aaa_title: 'First',
			bbb: 5,
			bbb_title: 'Second',
		},
	] );
	assert.deepEqual(
		postChartData( analyzed, titles, 'likes', day ).map(
			( point ) => point.aaa
		),
		[ 0, 2 ]
	);
	assert.deepEqual(
		postChartData( { ccc: analyzed.ccc }, titles, 'total', day ),
		[]
	);
	const single = postChartData( { bbb: analyzed.bbb }, titles, 'total', day );
	assert.equal( single.length, 2, 'A single point is drawn twice.' );
	assert.equal( single[ 1 ].bbb, 5 );
	assert.notEqual( single[ 0 ].key, single[ 1 ].key );
} );

test( 'the post chart’s breakdown and scale follow the metric', () => {
	const hours = [
		hour( '2026-12-02 03', { likesAdded: 1 } ),
		hour( '2026-12-02 13', { likesAdded: 3, commentsAdded: 2 } ),
	];

	const total = postBreakdown( hours, 'total' );
	assert.deepEqual( total.earlymorning, {
		total: 1,
		hours: 1,
		percent: '16.7',
	} );
	assert.deepEqual( total.afternoon, {
		total: 5,
		hours: 1,
		percent: '83.3',
	} );
	assert.deepEqual( postBreakdown( hours, 'shares' ).morning, {
		total: 0,
		hours: 0,
		percent: 0,
	} );
	assert.deepEqual( postYDomain( [], [] ), [ 0, 5 ] );
	assert.deepEqual( postYDomain( [ { a: 3 } ], [ 'a' ] ), [ 0, 10 ] );
	assert.deepEqual(
		postYDomain( [ { a: 21, b: 2 } ], [ 'a', 'b' ] ),
		[ 0, 40 ]
	);
	assert.deepEqual( postYDomain( [ { a: 101 } ], [ 'a' ] ), [ 0, 200 ] );
} );

test( 'the post list sorts, keeps or picks the compared posts, and compares five at most', () => {
	assert.deepEqual(
		nextSort(
			{ sortBy: 'commentCount', sortOrder: 'desc' },
			'commentCount'
		),
		{ sortBy: 'commentCount', sortOrder: 'asc', currentPage: 1 }
	);
	assert.deepEqual(
		nextSort(
			{ sortBy: 'commentCount', sortOrder: 'asc' },
			'commentCount'
		),
		{ sortBy: 'commentCount', sortOrder: 'desc', currentPage: 1 }
	);
	assert.equal(
		nextSort( { sortBy: 'title', sortOrder: 'asc' }, 'likesCount' )
			.sortOrder,
		'asc'
	);

	const rows = [
		{ entity: 'a', commentCount: 1 },
		{ entity: 'b', commentCount: 4 },
	];
	assert.deepEqual( comparedAfterLoad( rows, [], 1 ), [ 'b' ] );
	assert.deepEqual( comparedAfterLoad( rows, [ 'a', 'z' ], 1 ), [
		'a',
		'z',
	] );
	assert.deepEqual( comparedAfterLoad( rows, [ 'z' ], 1 ), [ 'b' ] );
	assert.deepEqual( comparedAfterLoad( rows, [ 'z' ], 2 ), [ 'z' ] );
	assert.deepEqual( comparedAfterLoad( [], [ 'a' ], 1 ), [] );

	assert.deepEqual( toggleCompared( [ 'a' ], 'b' ), {
		selected: [ 'a', 'b' ],
		refused: false,
	} );
	assert.deepEqual( toggleCompared( [ 'a', 'b' ], 'a' ), {
		selected: [ 'b' ],
		refused: false,
	} );
	const full = [ 'a', 'b', 'c', 'd', 'e' ];
	assert.equal( full.length, MAX_COMPARED );
	assert.deepEqual( toggleCompared( full, 'f' ), {
		selected: full,
		refused: true,
	} );
} );

test( 'the token charts read T4’s days as they are and its tasks as a list or an object', () => {
	assert.deepEqual(
		tokenChartData( [
			{ date: '2026-12-01', totalTokens: 3, promptTokens: 2 },
		] ),
		[
			{
				date: '2026-12-01',
				promptTokens: 2,
				completionTokens: 0,
				totalTokens: 3,
			},
		]
	);
	assert.deepEqual( tokenChartData( undefined ), [] );
	assert.deepEqual( taskSlices( [ { _id: 'moderation', totalTokens: 5 } ] ), [
		{ _id: 'moderation', totalTokens: 5 },
	] );
	assert.deepEqual( taskSlices( { moderation: { totalTokens: 5 } } ), [
		{ _id: 'moderation', totalTokens: 5 },
	] );
	assert.deepEqual( taskSlices( null ), [] );
	assert.equal( shortDay( '2026-12-01' ), '12/1' );
} );

test( 'the requests send the site’s cid and the range, and the hours come back in local time', async () => {
	const range = lastDaysRange( 0, NOW );
	answer = {
		success: true,
		statsByHour: [ hour( '2026-12-06 20' ) ],
		postStatsByHour: [ hour( '2026-12-06 15' ) ],
	};

	const site = await fetchStats( 'ignored', range.dateFrom, range.dateTo );
	const post = await fetchPostAnalytics( 'f'.repeat( 24 ), 'ignored', range );
	await fetchPostListStats( 'ignored', {
		page: 2,
		sortBy: 'likesCount',
		sortOrder: 'asc',
		...range,
	} );
	await fetchModerationAnalytics(
		'ignored',
		range.dateFrom,
		range.dateTo,
		'all',
		'moderation'
	);

	assert.equal( site.statsByHour[ 0 ].dateHour, '2026-12-07 05' );
	assert.equal( post.postStatsByHour[ 0 ].dateHour, '2026-12-07 00' );
	assert.deepEqual(
		sent.map( ( url ) =>
			url.pathname.replace( '/wp-json/quelora/v1/admin', '' )
		),
		[
			'/stats/get',
			`/stats/get/post/${ 'f'.repeat( 24 ) }`,
			'/stats/get/posts/list',
			'/stats/get/moderation-analytics',
		]
	);
	const range0 = {
		cid: 'local',
		dateFrom: '2026-12-06T15:00:00.000Z',
		dateTo: '2026-12-07T14:59:59.999Z',
	};
	assert.deepEqual( Object.fromEntries( sent[ 0 ].searchParams ), range0 );
	assert.deepEqual( Object.fromEntries( sent[ 2 ].searchParams ), {
		...range0,
		page: '2',
		limit: '10',
		sortBy: 'likesCount',
		sortOrder: 'asc',
	} );
	assert.deepEqual( Object.fromEntries( sent[ 3 ].searchParams ), {
		...range0,
		taskType: 'moderation',
	} );
} );

test( 'the dashboard loads today, again for a new range, and refreshes in real-time mode only', async () => {
	mock.timers.enable( { apis: [ 'setInterval' ] } );
	globalThis.document = {
		hidden: false,
		addEventListener() {},
		removeEventListener() {},
	};
	try {
		answer = { success: true, totalUsers: 3, statsByHour: [] };
		const hook = renderHook( () => useDashboardStats() );
		await settle();

		assert.equal( sent.length, 1 );
		assert.equal( hook.result.current.stats.totalUsers, 3 );
		const today = lastDaysRange( 0 );
		assert.equal(
			sent[ 0 ].searchParams.get( 'dateFrom' ),
			today.dateFrom.toISOString()
		);
		mock.timers.tick( 60000 );
		await settle();
		assert.equal( sent.length, 1, 'No refresh outside real-time mode.' );

		const from = new Date( 2026, 10, 1 );
		const to = new Date( 2026, 10, 30, 23, 59, 59, 999 );
		hook.result.current.onDateRangeChange( from, to );
		await settle();
		await settle();
		assert.equal( sent.length, 2 );
		assert.equal(
			sent[ 1 ].searchParams.get( 'dateFrom' ),
			from.toISOString()
		);

		hook.result.current.onRealTimeToggle( true );
		await settle();
		assert.equal( sent.length, 3, 'Turning it on loads at once.' );
		mock.timers.tick( 29999 );
		await settle();
		assert.equal( sent.length, 3 );
		mock.timers.tick( 1 );
		await settle();
		assert.equal( sent.length, 4, 'Then every 30 seconds.' );

		hook.result.current.onDateRangeChange( from, to );
		await settle();
		assert.equal( hook.result.current.isRealTimeActive, false );
		hook.unmount();
	} finally {
		mock.timers.reset();
		delete globalThis.document;
	}
} );
